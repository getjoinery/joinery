#!/bin/bash
# @joinery-test
# name: host_housekeeping
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 600
# covers: [maintenance_scripts/install_tools/host_housekeeping.sh, maintenance_scripts/sysadmin_tools/tune_php_fpm.sh, maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh, maintenance_scripts/sysadmin_tools/_memory_plan.sh, maintenance_scripts/install_tools/_host_files.sh, maintenance_scripts/install_tools/_kernel_settings.sh, public_html/includes/cloudflare_ip_ranges.txt]
#
# host_housekeeping.sh (specs/post_release_fleet_defects.md B2) run in its
# override mode against a temporary /etc as an unprivileged user: it writes
# both fail2ban drop-ins whole, removes a jail.local that is jail.conf plus an
# enabling block - install.sh's text or docker-prod's (the duplicate [sshd]
# fail2ban 1.0.2 refuses) - leaves a jail.local with any other content and
# warns when that one repeats a section, writes the Apache remoteip
# configuration from the one Cloudflare range list, writes the Apache jails
# ONLY when that configuration is in place (a jail on a log naming the peer
# would ban the edge), and a second run changes no file. In a container the
# proxies Apache trusts are its own network's gateways, IPv4 and IPv6, and its
# address-selection table puts IPv6 first (node_outbound_and_transfer WP2).
# Where fail2ban-client
# is installed, the drop-ins are also parsed by fail2ban itself.
#
# PostgreSQL answers only locally: a standalone server's pg_hba keeps its local
# and loopback rules and gains the listen drop-in; a container admits its
# gateway (the Docker host) and nothing else. A config/postgres_access.conf
# left behind is not read, and is named once.
#
# Automatic updates reach the ondrej PHP and apt.postgresql.org repositories
# (specs/standalone_boxes_ubuntu_2604.md B1): their origins are named in a
# drop-in while the box carries them, no other outside repository ever is, and
# the drop-in goes when both do. Where apt-config is installed, apt itself reads
# the drop-in's origins onto its allowed list. Docker's origin is named only on
# a host with the engine installed from Docker's repository, after live-restore
# is written into daemon.json (other keys kept) and the engine is pinned to its
# installed series; a daemon.json that cannot take it drops the origin.
#
# Postfix's queue: where Postfix is configured and its queue was never made (a
# container whose Postfix never started), the run creates it, so sendmail
# accepts mail instead of waiting forever; with the queue in place, or no
# Postfix configuration, it says nothing.
#
# A logrotate file an OS upgrade left obsolete (a fake dpkg status): removed
# when still as its package shipped it, kept and named when someone edited it.

set -u
SITE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$SITE_ROOT/maintenance_scripts/install_tools/host_housekeeping.sh"
RANGES="$SITE_ROOT/public_html/includes/cloudflare_ip_ranges.txt"
T=$(mktemp -d)
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

tree_sum() { (cd "$1" && find . \( -type f -o -type l \) | LC_ALL=C sort | while IFS= read -r f; do
    if [ -L "$f" ]; then printf '%s -> %s\n' "$f" "$(readlink "$f")"; else printf '%s %s\n' "$f" "$(md5sum < "$f" | cut -c1-32)"; fi
done | md5sum | cut -c1-32); }

legacy_block() { cat <<'EOF'

# Enable SSH protection
[sshd]
enabled = true

# Enable basic Apache protection
[apache-auth]
enabled = true

[apache-badbots]
enabled = true

[apache-noscript]
enabled = true

[apache-overflows]
enabled = true
EOF
}

echo "== the script exists, parses, and skips without root or an override =="
chk "parses" "$(bash -n "$SCRIPT" && echo ok)" "ok"
chk "not root and no override: skips with exit 0" "$(bash "$SCRIPT" >/dev/null 2>&1; echo $?)" "0"
chk "and writes nothing to /etc (says so)" "$(bash "$SCRIPT" 2>&1 | grep -c 'not root - skipping')" "1"

echo "== a host built by the old recipe =="
R="$T/host"
mkdir -p "$R/etc/fail2ban/jail.d" "$R/etc/apache2/conf-available" "$R/etc/apache2/mods-enabled"
# Apache on the event worker model, as every install leaves it.
touch "$R/etc/apache2/mods-enabled/mpm_event.load"
# mod_http2 as a2enmod leaves it: the module, and Ubuntu's own settings for it.
touch "$R/etc/apache2/mods-enabled/http2.load"
# Apache hands PHP to PHP-FPM, as every install leaves it.
touch "$R/etc/apache2/mods-enabled/proxy_fcgi.load"
ln -s ../mods-available/http2.conf "$R/etc/apache2/mods-enabled/http2.conf"
# A jail.conf that already declares [sshd] and the apache sections, as the real one does.
printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n\n[apache-auth]\nport = http,https\n' > "$R/etc/fail2ban/jail.conf"
{ cat "$R/etc/fail2ban/jail.conf"; legacy_block; } > "$R/etc/fail2ban/jail.local"

out="$(JOINERY_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "runs no system command (says override mode)" "$(echo "$out" | grep -c 'override mode')" "1"
chk "writes jail.d/joinery-sshd.local" "$( [ -f "$R/etc/fail2ban/jail.d/joinery-sshd.local" ] && echo yes )" "yes"
chk "the sshd drop-in enables the jail once" "$(grep -c '^\[sshd\]' "$R/etc/fail2ban/jail.d/joinery-sshd.local")" "1"
chk "with the ban policy" "$(grep -cE '^(bantime = 1h|findtime = 10m|maxretry = 3)$' "$R/etc/fail2ban/jail.d/joinery-sshd.local")" "3"
chk "writes jail.d/joinery-apache.local (Apache is present)" "$( [ -f "$R/etc/fail2ban/jail.d/joinery-apache.local" ] && echo yes )" "yes"
chk "all four apache jails" "$(grep -cE '^\[apache-(auth|badbots|noscript|overflows)\]$' "$R/etc/fail2ban/jail.d/joinery-apache.local")" "4"
chk "each on the file backend (Debian defaults every jail to the journal)" "$(grep -c '^backend = auto$' "$R/etc/fail2ban/jail.d/joinery-apache.local")" "4"
chk "watching the site logs as well as /var/log/apache2" "$(grep -c '/var/www/html/\*/logs/' "$R/etc/fail2ban/jail.d/joinery-apache.local")" "8"
chk "including a Docker host's proxy vhost logs (proxy_access.log, proxy_error.log)" "$(grep -cE '/var/www/html/\*/logs/proxy_(access|error)\.log$' "$R/etc/fail2ban/jail.d/joinery-apache.local")" "4"
chk "the access-log jail reads the access logs" "$(sed -n '/^\[apache-badbots\]/,/^\[/p' "$R/etc/fail2ban/jail.d/joinery-apache.local" | grep -cE 'apache_access_log|/access\.log|/proxy_access\.log')" "3"
chk "removes the jail.local that was jail.conf plus our block" "$( [ ! -e "$R/etc/fail2ban/jail.local" ] && echo gone )" "gone"
chk "and says why" "$(echo "$out" | grep -c 'removed .*jail.local')" "1"
chk "jail.conf itself is untouched" "$(printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n\n[apache-auth]\nport = http,https\n' | cmp -s - "$R/etc/fail2ban/jail.conf" && echo same)" "same"

echo "== the Apache side =="
CONF="$R/etc/apache2/conf-available/joinery-remoteip.conf"
chk "writes conf-available/joinery-remoteip.conf" "$( [ -f "$CONF" ] && echo yes )" "yes"
chk "enables it" "$(readlink "$R/etc/apache2/conf-enabled/joinery-remoteip.conf")" "../conf-available/joinery-remoteip.conf"
chk "reads X-Forwarded-For" "$(grep -c '^RemoteIPHeader X-Forwarded-For$' "$CONF")" "1"
want_ranges="$(grep -vE '^[[:space:]]*(#|$)' "$RANGES" | tr -d '[:blank:]')"
got_ranges="$(sed -n 's/^RemoteIPTrustedProxy //p' "$CONF")"
chk "trusts exactly the ranges in includes/cloudflare_ip_ranges.txt, in order" "$got_ranges" "$want_ranges"
chk "at least the fifteen IPv4 and seven IPv6 ranges Cloudflare publishes" "$( [ "$(echo "$got_ranges" | wc -l)" -ge 22 ] && echo yes )" "yes"
chk "no internal proxy on a bare-metal host (only the container has a bridge)" "$(grep -c '^RemoteIPInternalProxy' "$CONF")" "0"
chk "combined logs %a (the resolved client), not %h (the peer)" "$(grep -c '^LogFormat "%a %l %u %t' "$CONF")" "1"
chk "vhost_combined too" "$(grep -c '^LogFormat "%v:%p %a %l %u %t' "$CONF")" "1"
chk "and no format logs %h" "$(grep '^LogFormat' "$CONF" | grep -c '%h')" "0"

echo "== Apache names no version and no operating system =="
BANNER="$R/etc/apache2/conf-available/zz-joinery-banner.conf"
chk "a server installed before the banner file existed gets it" \
    "$(grep -vE '^[[:space:]]*(#|$)' "$BANNER" 2>/dev/null | paste -sd '|')" "ServerTokens Prod|ServerSignature Off"
chk "enabled" "$(readlink "$R/etc/apache2/conf-enabled/zz-joinery-banner.conf")" "../conf-available/zz-joinery-banner.conf"

echo "== HTTP/2 for the visitors who reach this Apache (specs/apache_http2.md) =="
H2="$R/etc/apache2/conf-available/joinery-http2.conf"
chk "writes conf-available/joinery-http2.conf" "$( [ -f "$H2" ] && echo yes )" "yes"
chk "enables it" "$(readlink "$R/etc/apache2/conf-enabled/joinery-http2.conf")" "../conf-available/joinery-http2.conf"
chk "its directives are exactly these, inside the module's guard" \
    "$(grep -vE '^[[:space:]]*(#|$)' "$H2" | paste -sd '|')" "<IfModule http2_module>|Protocols h2 http/1.1|H2MaxSessionStreams 20|H2WindowSize 1048576|</IfModule>"
chk "HTTP/2 without TLS is not offered" "$(grep -v '^#' "$H2" | grep -c 'h2c')" "0"
chk "Ubuntu's http2.conf, which offers it, is out of mods-enabled and the module stays" \
    "$( [ ! -L "$R/etc/apache2/mods-enabled/http2.conf" ] && [ -e "$R/etc/apache2/mods-enabled/http2.load" ] && echo ok )" "ok"
chk "says what a real run would enable" "$(echo "$out" | grep -c 'would run: a2enmod http2; a2enconf joinery-http2')" "1"

echo "== an upload is received whole before PHP is asked (what it does: slow_upload_gate.sh) =="
UPL="$R/etc/apache2/conf-available/joinery-uploads.conf"
chk "writes conf-available/joinery-uploads.conf" "$( [ -f "$UPL" ] && echo yes )" "yes"
chk "enables it" "$(readlink "$R/etc/apache2/conf-enabled/joinery-uploads.conf")" "../conf-available/joinery-uploads.conf"
chk "all of it inside the module's guard and for PHP only" \
    "$(grep -vE '^[[:space:]]*(#|$)' "$UPL" | sed -n '1p;2p;$p' | paste -sd '|')" '<IfModule charset_lite_module>|<FilesMatch "\.ph(?:ar|p|tml)$">|</IfModule>'
chk "says what a real run would enable" "$(echo "$out" | grep -c 'would run: a2enmod charset_lite; a2enconf joinery-uploads')" "1"
UPD="$R/etc/systemd/system/apache2.service.d/joinery-uploads.conf"
# One percent sign: systemd hands the size to the mount as written, and a
# doubled one is a mount that fails and an Apache that does not start.
chk "Apache's service is given a /tmp of its own, of a fixed size, and no other place for a waiting upload" \
    "$(grep -vE '^(#|$)' "$UPD" | paste -sd '|')" \
    "[Service]|PrivateTmp=no|TemporaryFileSystem=/tmp:rw,size=15%,mode=1777,nosuid,nodev,noexec|TemporaryFileSystem=/var/tmp:ro|TimeoutStopSec=10"
chk "and says that takes a restart" "$(echo "$out" | grep -c 'would run: systemctl daemon-reload; systemctl restart apache2')" "1"
eval "$(sed -n '/^upl_own_tmp()/,/^}/p' "$SCRIPT")"
MI="$T/mountinfo"; mkdir -p "$MI"
printf '66 47 0:42 / /tmp rw,nosuid,nodev shared:98 - tmpfs tmpfs rw,size=7855656k\n' > "$MI/machine"
printf '592 366 0:42 / /tmp rw shared:533 master:98 - tmpfs tmpfs rw\n88 592 0:42 /systemd-private-x-apache2.service-y/tmp /tmp rw shared:534 master:98 - tmpfs tmpfs rw\n' > "$MI/private"
printf '375 268 0:67 / /tmp rw,nosuid,nodev,noexec shared:562 - tmpfs tmpfs rw,size=2356700k\n' > "$MI/own"
printf '66 47 8:1 / / rw - ext4 /dev/sda1 rw\n' > "$MI/disk"
own() { upl_own_tmp "$MI/$1" "$MI/$2" && echo own || echo shared; }
chk "a private /tmp, a folder of the machine's, is not one of its own" "$(own machine private)" "shared"
chk "a mount of Apache's own is" "$(own machine own)" "own"
chk "also where the machine's /tmp is on its disk" "$(own disk own)" "own"
chk "and an Apache with none is not taken for one that has" "$(own disk disk)" "shared"

echo "== what no site uses is off =="
RT="$T/trim"
mkdir -p "$RT/etc/apache2/mods-enabled" "$RT/etc/apache2/conf-available" "$RT/etc/apache2/conf-enabled" "$RT/etc/php/8.5/fpm/conf.d" "$RT/etc/php/8.5/mods-available" "$RT/usr/sbin"
touch "$RT/usr/sbin/php-fpm8.5"
for m in mpm_event proxy_fcgi autoindex negotiation auth_basic authn_core authn_file authz_user authz_core authz_host access_compat status dir; do touch "$RT/etc/apache2/mods-enabled/$m.load"; done
touch "$RT/etc/apache2/mods-enabled/autoindex.conf" "$RT/etc/apache2/conf-enabled/serve-cgi-bin.conf" "$RT/etc/apache2/conf-enabled/javascript-common.conf" "$RT/etc/apache2/conf-enabled/security.conf"
for e in 20-calendar 20-ftp 20-gettext 20-soap 20-xsl 20-readline 20-curl; do touch "$RT/etc/php/8.5/fpm/conf.d/$e.ini" "$RT/etc/php/8.5/mods-available/${e#20-}.ini"; done
cat > "$RT/etc/apache2/apache2.conf" <<'EOF'
<Directory /var/www/>
	Options -Indexes +FollowSymLinks
	AllowOverride All
</Directory>
<Directory /var/www/html>
    AllowOverride All
</Directory>
<Directory /srv/owner>
    AllowOverride All
</Directory>
EOF
outt="$(JOINERY_HOUSEKEEPING_ROOT="$RT" bash "$SCRIPT" 2>&1)"
chk "the modules a page needs stay, the others go" "$(ls "$RT/etc/apache2/mods-enabled" | grep -v 'http2\|charset' | paste -sd ' ')" \
    "authz_core.load authz_host.load dir.load mpm_event.load proxy_fcgi.load status.load"
chk "so do the CGI folder and Ubuntu's shared JavaScript" "$(ls "$RT/etc/apache2/conf-enabled" | grep -c 'cgi-bin\|javascript')" "0"
chk "another configuration stays" "$( [ -e "$RT/etc/apache2/conf-enabled/security.conf" ] && echo yes )" "yes"
chk ".htaccess is off in the folders install.sh named, and the owner's own folder is left alone" \
    "$(grep -o 'AllowOverride [A-Za-z]*' "$RT/etc/apache2/apache2.conf" | paste -sd '|')" "AllowOverride None|AllowOverride None|AllowOverride All"
chk "a stalled visitor has 2 minutes, PHP 5" "$(grep -vE '^(#|$)' "$RT/etc/apache2/conf-enabled/joinery-timeouts.conf" | sed 's/^ *//' | paste -sd '|')" \
    "Timeout 120|<IfModule proxy_module>|ProxyTimeout 300|</IfModule>"
chk "PHP answers web requests without what no page uses; gettext stays" "$(ls "$RT/etc/php/8.5/fpm/conf.d" | paste -sd ' ')" "20-curl.ini 20-gettext.ini 99-joinery-web.ini"
chk "and runs the file it is asked for or none" "$(grep -v '^;' "$RT/etc/php/8.5/fpm/conf.d/99-joinery-web.ini")" "cgi.fix_pathinfo = 0"
outt2="$(JOINERY_HOUSEKEEPING_ROOT="$RT" bash "$SCRIPT" 2>&1)"
chk "a second run finds nothing to do" "$(echo "$outt2" | grep -c 'switch\|wrote')" "0"
# One the deployed code declares: the site root's own list says so.
DECL="$T/declares"; mkdir -p "$DECL/public_html/utils"
echo '<?php echo "soap\nsodium\n";' > "$DECL/public_html/utils/list_dependencies.php"
JOINERY_HOUSEKEEPING_ROOT="$RT" bash "$SCRIPT" --machine "$DECL" > "$T/decl.out" 2>&1
chk "an extension the deployed code declares comes back on" "$(grep -c 'switched on for web requests, as the deployed code declares: soap' "$T/decl.out")" "1"
echo '<?php exit(1);' > "$DECL/public_html/utils/list_dependencies.php"
touch "$RT/etc/php/8.5/fpm/conf.d/20-ftp.ini"
JOINERY_HOUSEKEEPING_ROOT="$RT" bash "$SCRIPT" --machine "$DECL" > "$T/decl.out" 2>&1
chk "where the declarations cannot be read, nothing is switched" "$( [ -e "$RT/etc/php/8.5/fpm/conf.d/20-ftp.ini" ] && grep -c 'for web requests:' "$T/decl.out")" "0"

ceiling() (  # VALUE: the two lines after a converge
    local r="$T/ceil.$1"; mkdir -p "$r/etc/php/8.5/fpm" "$r/usr/sbin"; touch "$r/usr/sbin/php-fpm8.5"
    printf 'memory_limit = 128M\nmax_memory_limit = %s\n' "$1" > "$r/etc/php/8.5/fpm/php.ini"
    JOINERY_HOUSEKEEPING_ROOT="$r" bash "$SCRIPT" > /dev/null 2>&1
    grep memory_limit "$r/etc/php/8.5/fpm/php.ini" | paste -sd '|'
)
# With Apache's own commands standing in: a2dismod takes every module that needs
# the one named with it, and leaves a file that is no link.
SWITCHES="$(for f in apache_enabled_files apache_is_on apache_switch_off apache_off; do sed -n "/^$f()/,/^}/p" "$SCRIPT"; done)"
switching() (  # NEEDED [PATHS] - NEEDED: the module this machine's configuration uses. PATHS=1: it names its files by full path
    APACHE_DIR="$T/sw.${1:-none}${2:-}"; RUN_SYSTEM=1; FAILED=0; APACHE_DUE=0; NEEDED="$1"; FULL="${2:-}"; CALLS="$T/sw.calls"
    unset APACHE_CONFDIR; : > "$CALLS"
    mkdir -p "$APACHE_DIR/mods-enabled" "$APACHE_DIR/conf-enabled"
    touch "$APACHE_DIR"/mods-enabled/{access_compat,auth_basic,authn_core,authz_core}.load
    say() { echo "$*"; }; warn() { echo "WARN $*"; }
    here() { echo "${APACHE_CONFDIR:-$APACHE_DIR}/mods-enabled"; }
    live() { [ -n "${APACHE_CONFDIR:-}" ] || echo "$*" >> "$CALLS"; }
    a2dismod() { local m="${*: -1}"; live off; [ "$m" = "${REAL_FILE:-}" ] && return 1; rm -f "$(here)/$m.load"; [ "$m" = authn_core ] && rm -f "$(here)/access_compat.load"; return 0; }
    a2enmod() { live on; touch "$(here)/${*: -1}.load"; }
    apache2ctl() { local d; d="$(here)"; [ -n "$FULL" ] && d="$APACHE_DIR/mods-enabled"; [ -z "$NEEDED" ] || [ -e "$d/$NEEDED.load" ]; }
    eval "$SWITCHES"
    apache_off "password files" auth_basic authn_core
    echo "$(ls "$APACHE_DIR/mods-enabled" | paste -sd ' ') due=$APACHE_DUE failed=$FAILED live=$(paste -sd ' ' "$CALLS")"
)
STAYS="password files stays on: this machine's Apache configuration uses it|access_compat.load auth_basic.load authn_core.load authz_core.load due=0 failed=0"
chk "a group the configuration uses stays on, and the machine's own files are not touched to find out" "$(switching access_compat | paste -sd '|')" "$STAYS live="
chk "found out only on the live files, it is put back with what went with it" "$(switching access_compat 1 | paste -sd '|')" "$STAYS live=off off on on on"
chk "one nothing uses goes" "$(switching '' | paste -sd '|')" "switched off password files: auth_basic authn_core|authz_core.load due=1 failed=0 live=off off"
chk "a module that is a file of its own is named, and not counted as switched off" "$(REAL_FILE=auth_basic switching '' | paste -sd '|' | sed 's/ (a file.*by hand)//')" \
    "WARN could not switch off password files: auth_basic|switched off password files: authn_core|auth_basic.load authz_core.load due=1 failed=0 live=off off"

echo "== where another program's site is served too, what is on stays on =="
RO="$T/other"
mkdir -p "$RO/etc/apache2/mods-enabled" "$RO/etc/apache2/conf-available" "$RO/etc/apache2/conf-enabled" "$RO/etc/apache2/sites-enabled" \
    "$RO/etc/php/8.5/fpm/conf.d" "$RO/usr/sbin" "$RO/var/www/html/st/public_html" "$RO/var/www/html/st/static_files" "$RO/var/www/html/blog"
touch "$RO/usr/sbin/php-fpm8.5" "$RO/etc/apache2/mods-enabled/mpm_event.load" "$RO/etc/apache2/mods-enabled/autoindex.load" "$RO/etc/php/8.5/fpm/conf.d/20-soap.ini" \
    "$RO/var/www/html/st/public_html/serve.php" "$RO/var/www/html/blog/.htaccess"
printf '<Directory /var/www/>\n    AllowOverride All\n</Directory>\n' > "$RO/etc/apache2/apache2.conf"
sed -e 's|{{DOMAIN_NAME}}|s.test|g' -e 's|{{SITE_NAME}}|st|g' "$SITE_ROOT/maintenance_scripts/install_tools/default_virtualhost.conf" > "$RO/etc/apache2/sites-enabled/st.conf"
printf '<VirtualHost *:80>\n    DocumentRoot "/var/www/html/blog"\n</VirtualHost>\n' > "$RO/etc/apache2/sites-enabled/blog.conf"
state() { echo "$( [ -e "$RO/etc/apache2/mods-enabled/autoindex.load" ] && echo mod) $(grep -om1 'AllowOverride [A-Za-z]*' "$RO/etc/apache2/apache2.conf") $( [ -e "$RO/etc/php/8.5/fpm/conf.d/20-soap.ini" ] && echo ext) $( [ -e "$RO/etc/php/8.5/fpm/conf.d/99-joinery-web.ini" ] && echo ini)"; }
oute="$(JOINERY_HOUSEKEEPING_ROOT="$RO" bash "$SCRIPT" 2>&1)"
chk "Apache's modules, .htaccess and PHP's extensions" "$(state)" "mod AllowOverride All ext "
chk "and the run names the site" "$(echo "$oute" | grep -c 'another site is served here (/var/www/html/blog)')" "1"
chk "the Joinery site's folder is closed all the same" "$(grep -c '^<Directory "/var/www/html/st">$' "$RO/etc/apache2/conf-enabled/joinery-site-folders.conf")" "1"
rm -f "$RO/etc/apache2/sites-enabled/blog.conf"
JOINERY_HOUSEKEEPING_ROOT="$RO" bash "$SCRIPT" > /dev/null 2>&1
chk "with that site gone, they go" "$(state)" " AllowOverride None  ini"

echo "== a site's folder is closed only while everything served inside it has a rule of its own =="
CLOSED="$RO/etc/apache2/conf-enabled/joinery-site-folders.conf"
run_o() { JOINERY_HOUSEKEEPING_ROOT="$RO" bash "$SCRIPT" 2>&1; }
closed() { [ -L "$CLOSED" ] || [ -e "$CLOSED" ] || { echo none; return; }; sed -n 's/^<Directory "\(.*\)">$/\1/p' "$CLOSED" | paste -sd ' '; }
left_out() { oute="$(run_o)"; echo "$(closed) / $(echo "$oute" | sed -n 's/.*WARNING - \(.*\) is served by no rule of its own, so \(.*\) is not closed.*/\1 leaves \2/p' | paste -sd '|')"; }
ST='/var/www/html/st'
RULE() { printf '<Directory %s>\n    Require all granted\n</Directory>\n' "$1"; }
site_conf() { { printf '<VirtualHost *:80>\n    DocumentRoot %s/public_html\n' "$ST"; cat; printf '</VirtualHost>\n'; } > "$RO/etc/apache2/sites-enabled/st.conf"; }
run_o > /dev/null
chk "the shipped vhost: closed" "$(closed)" "$ST"
site_conf < /dev/null
chk "its rule gone from the vhost: the refusal goes too, link and file" "$(left_out) $(ls "$RO/etc/apache2/conf-available" | grep -c site-folders)" "none / $ST/public_html leaves $ST 0"
chk "and nothing is left to change" "$(run_o | grep -c 'site-folders')" "0"
RULE "$ST/public_html" | site_conf
chk "the rule back: closed again" "$(left_out)" "$ST / "
{ RULE "$ST/public_html"; printf 'Alias /static_files/ "%s/static_files/"\n' "$ST"; } | site_conf
chk "an alias with no rule of its own" "$(left_out)" "none / $ST/static_files leaves $ST"
{ RULE "$ST/public_html"; RULE "\"$ST/static_files/\""; printf '    alias \\\n /static_files/ "%s/static_files/"\n' "$ST"; } | site_conf
chk "with one, written another way" "$(left_out)" "$ST / "
printf '<VirtualHost *:80>\n    ServerName two.test\n    DocumentRoot %s/public_html\n</VirtualHost>\n' "$ST" > "$RO/etc/apache2/sites-enabled/two.conf"
chk "a second website on the same pages, opened by the first one's rule only" "$(left_out)" "none / $ST/public_html leaves $ST"
printf '<VirtualHost *:80>\n    ServerName two.test\n    DocumentRoot %s/landing\n</VirtualHost>\n' "$ST" > "$RO/etc/apache2/sites-enabled/two.conf"
chk "a second website in a folder beside them" "$(left_out)" "none / $ST/landing leaves $ST"
RULE "$ST/landing" > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
chk "the same with a rule for the whole machine" "$(left_out)" "$ST / "
printf 'AliasMatch ^/pics/(.*)$ %s/pictures/$1\n' "$ST" > "$RO/etc/apache2/conf-enabled/zz-owner.conf"; rm -f "$RO/etc/apache2/sites-enabled/two.conf"
chk "an alias for every website" "$(left_out)" "none / $ST/pictures/\$1 leaves $ST"
printf 'Alias /x ${PICTURES}/x\n' > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
chk "an alias whose folder is not known here" "$(left_out)" "none / \${PICTURES}/x leaves $ST"
printf 'WSGIScriptAlias /api %s/wsgi/app.py\n' "$ST" > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
chk "a program beside the pages" "$(left_out)" "none / $ST/wsgi/app.py leaves $ST"
printf 'PassengerAppRoot %s/ruby\n' "$ST" > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
oute="$(run_o)"
chk "a directive this script does not know: named, with no advice to open it" "$(closed) $(echo "$oute" | grep -c "a PassengerAppRoot line names $ST/ruby, and whether that serves it is not known here, so $ST is not closed")" "none 1"
printf 'RewriteEngine on\nRewriteRule "^/p/(.*)$" "%s/cache/$1" [L]\n' "$ST" > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
chk "a rewrite to a file" "$(left_out)" "none / $ST/cache/\$1 leaves $ST"
{ printf '# Alias /old %s/old\nCustomLog "%s/logs/x.log" combined\nSetEnv DATA %s/data\nphp_admin_value error_log %s/logs/php.log\nSSLCACertificateFile %s/config/ca.pem\n' "$ST" "$ST" "$ST" "$ST" "$ST"; } > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
chk "a comment, a log and a variable serve nothing" "$(left_out)" "$ST / "
rm -f "$RO/etc/apache2/conf-enabled/zz-owner.conf"
in_block() { { printf '<Directory %s/public_html>\n' "$ST"; printf '%s\n' "$@"; printf '</Directory>\n'; } | site_conf; left_out; }
NOT="none / $ST/public_html leaves $ST"
chk "a rule for some of its files opens those, not the folder" "$(in_block '<Files "robots.txt">' 'Require all granted' '</Files>')" "$NOT"
chk "one for some requests" "$(in_block '<Limit GET>' 'Require all granted' '</Limit>')" "$NOT"
chk "one under a condition" "$(in_block '<IfModule mod_nosuch.c>' 'Require all granted' '</IfModule>')" "$NOT"
chk "one turned round" "$(in_block '<RequireNone>' 'Require all granted' '</RequireNone>')" "$NOT"
chk "beside such a block, it opens the folder" "$(in_block '<Files "x">' 'Require all denied' '</Files>' 'Require all granted')" "$ST / "
chk "and so it does wrapped as Apache's own examples are" "$(in_block '<IfModule mod_authz_core.c>' '<RequireAll>' 'Require all granted' 'Require not ip 192.0.2.1' '</RequireAll>' '</IfModule>')" "$ST / "
{ echo '<IfModule mod_ssl.c>'; cat "$RO/etc/apache2/sites-enabled/st.conf"; echo '</IfModule>'; } > "$T/st.wrapped"; cp "$T/st.wrapped" "$RO/etc/apache2/sites-enabled/st.conf"
chk "a website that is itself under a condition, as certbot writes one" "$(left_out)" "$ST / "
unsure() { echo "$(closed) $(echo "$oute" | grep -c "could not tell what the websites here serve from it, so $ST is not closed")"; }
in_block 'AuthMerging And' 'Require all granted' > /dev/null; oute="$(run_o)"
chk "rules that add to the folder's above: left out, said" "$(unsure)" "none 1"
RULE "$ST/public_html" | site_conf; run_o > /dev/null
mkdir -p "$T/awkbin"; printf '#!/bin/bash\ncase "$*" in *authmerging*) exit 2;; esac\nexec %s "$@"\n' "$(command -v awk)" > "$T/awkbin/awk"; chmod 755 "$T/awkbin/awk"
oute="$(PATH="$T/awkbin:$PATH" run_o)"
chk "the reading itself fails: left out, said" "$(unsure)" "none 1"
printf '#!/bin/bash\ncase "$*" in *authmerging*) exit 1;; esac\nexec %s "$@"\n' "$(command -v awk)" > "$T/awkbin/awk"
oute="$(PATH="$T/awkbin:$PATH" run_o)"
chk "whatever status it leaves" "$(unsure)" "none 1"
run_o > /dev/null; mkdir -p "$T/nobin"; printf '#!/bin/bash\necho "mktemp: No space left on device" >&2; exit 1\n' > "$T/nobin/mktemp"; chmod 755 "$T/nobin/mktemp"
whole() { (cd "$RO" && find etc -type f -exec md5sum {} + | sort; find etc -type l | sort) | md5sum; }
before="$(whole)"; oute="$(PATH="$T/nobin:$PATH" run_o)"; rc=$?
chk "a run with no room for temporary files changes nothing, and says so" "$rc $([ "$before" = "$(whole)" ] && echo same) $(closed) $(echo "$oute" | grep -c 'no room for temporary files')" "1 same $ST 1"
printf '#!/bin/bash\nn=$(cat %s/count 2>/dev/null || echo 0); echo $((n + 1)) > %s/count; [ $n -lt %s ] || exit 1\nexec %s "$@"\n' "$T" "$T" 1 "$(command -v mktemp)" > "$T/nobin/mktemp"
rm -f "$T/count"; PATH="$T/nobin:$PATH" run_o > /dev/null
chk "nor does one that runs out on the way take the refusal away" "$(closed)" "$ST"
mkdir -p "$RO/var/www/html/app/public_html"; printf '<VirtualHost *:80>\n    DocumentRoot /var/www/html/app/public_html\n%s\n</VirtualHost>\n' "$(RULE /var/www/html/app/public_html)" > "$RO/etc/apache2/sites-enabled/app.conf"
mkdir -p "$RO/var/www/html/st_test/public_html"; printf '<VirtualHost *:80>\n    DocumentRoot %s_test/public_html\n%s\n</VirtualHost>\n' "$ST" "$(RULE "${ST}_test/public_html")" > "$RO/etc/apache2/sites-enabled/st_test.conf"
chk "another program's folder is its own business; a site's test folder is ours" "$(left_out)" "$ST ${ST}_test / "
mv "$RO/var/www/html/app/public_html" "$RO/var/www/html/app/p"; mkdir -p "$RO/var/www/html/app/public_html" "$RO/var/www/html/app/config"; touch "$RO/var/www/html/app/config/Globalvars_site.php"
chk "a folder with a Joinery site's settings in it is ours without its pages" "$(left_out)" "/var/www/html/app $ST ${ST}_test / "
rm -r "$RO/var/www/html/app" "$RO/var/www/html/st_test" "$RO/etc/apache2/sites-enabled/app.conf" "$RO/etc/apache2/sites-enabled/st_test.conf"
cp -r "$RO/var/www/html/st" "$RO/var/www/html/st2"; sed "s|$ST/|${ST}2/|g" "$RO/etc/apache2/sites-enabled/st.conf" | sed '/^<Directory/,/^<\/Directory/d' > "$RO/etc/apache2/sites-enabled/st2.conf"
chk "one of two sites left out: the other stays closed" "$(left_out)" "$ST / ${ST}2/public_html leaves ${ST}2"
rm -rf "$RO/var/www/html/st2" "$RO/etc/apache2/sites-enabled/st2.conf"
bad=""
for tpl in "$SITE_ROOT"/maintenance_scripts/install_tools/default_virtualhost.conf "$SITE_ROOT"/maintenance_scripts/install_tools/vhost_history/default_virtualhost-*.conf; do
    sed -e 's|{{DOMAIN_NAME}}|s.test|g' -e 's|{{SITE_NAME}}|st|g' "$tpl" > "$RO/etc/apache2/sites-enabled/st.conf"
    [ "$(left_out)" = "$ST / " ] || bad="$bad $(basename "$tpl")"
done
chk "every site vhost ever shipped: closed" "$bad" ""

echo "== Ubuntu's default site is off, and an unclaimed request gets an empty folder =="
MAIN="$RO/etc/apache2/apache2.conf"; DEF="$RO/etc/apache2/sites-available/000-default.conf"
mkdir -p "$RO/etc/apache2/sites-available" "$RO/var/lib/dpkg"
default_on() { printf '<VirtualHost *:80>\n    DocumentRoot %s\n</VirtualHost>\n' "${1:-/var/www/html}" > "$DEF"; ln -sfn ../sites-available/000-default.conf "$RO/etc/apache2/sites-enabled/000-default.conf"; }
default_on
printf 'Package: apache2\nStatus: install ok installed\nConffiles:\n %s %s\n\n' /etc/apache2/sites-available/000-default.conf "$(md5sum < "$DEF" | cut -d' ' -f1)" > "$RO/var/lib/dpkg/status"
default_is() { oute="$(run_o)"; echo "$([ -L "$RO/etc/apache2/sites-enabled/000-default.conf" ] && echo on || echo off) $(echo "$oute" | grep -o '000-default stays on.*' | paste -sd '|')"; }
rm -rf "$RO/var/www/html/blog"; echo '<title>Apache2 Ubuntu Default Page: It works</title>' > "$RO/var/www/html/index.html"
chk "as Ubuntu ships it, over Ubuntu's page and the sites" "$(default_is)" "off "
chk "its file stays, to be switched on again" "$([ -f "$DEF" ] && echo there)" "there"
default_on; echo mine > "$RO/var/www/html/index.html"
chk "over somebody's page" "$(default_is)" "on 000-default stays on: it serves /var/www/html/index.html"
rm "$RO/var/www/html/index.html"; mkdir -p "$RO/var/www/html/wiki"; touch "$RO/var/www/html/wiki/index.php"
chk "over somebody's program" "$(default_is)" "on 000-default stays on: it serves /var/www/html/wiki/index.php"
rm -r "$RO/var/www/html/wiki"; echo '# mine' >> "$DEF"
chk "changed" "$(default_is)" "on 000-default stays on, though it serves the folder above this machine's sites: it is not Ubuntu's own any more"
chk "the sites' folders are closed to it all the same" "$(closed)" "$ST"
default_on /srv/mine
chk "an owner's own site under that name is nobody's business" "$(default_is)" "on "
rm "$RO/etc/apache2/sites-enabled/000-default.conf"
chk "the empty folder is there, and named once at the end of apache2.conf" "$([ -d "$RO/var/www/unmatched" ] && echo there) $(grep -c '^DocumentRoot /var/www/unmatched$' "$MAIN") $(tail -1 "$MAIN")" "there 1 # END joinery unmatched-request root"
sed -i '/^# BEGIN joinery unmatched/,/^# END joinery unmatched/d' "$MAIN"; echo 'DocumentRoot /srv/main' > "$RO/etc/apache2/conf-enabled/zz-owner.conf"
run_o > /dev/null
chk "an owner's own folder for it is kept" "$(grep -c unmatched "$MAIN")" "0"
rm "$RO/etc/apache2/conf-enabled/zz-owner.conf"; mv "$RO/var/www/html/st" "$RO/var/www/st.away"; default_on
printf 'Package: apache2\nStatus: install ok installed\nConffiles:\n %s %s\n\n' /etc/apache2/sites-available/000-default.conf "$(md5sum < "$DEF" | cut -d' ' -f1)" > "$RO/var/lib/dpkg/status"
chk "a machine with no Joinery site keeps both as they are" "$(default_is)$(grep -c unmatched "$MAIN")" "on 0"
mkdir -p "$RO/var/www/html/box/logs"
chk "a container host, whose folder holds the site's proxy logs: both changed" "$(default_is)$(grep -c '^DocumentRoot' "$MAIN")" "off 1"
rm -r "$RO/var/www/html/box"; mv "$RO/var/www/st.away" "$RO/var/www/html/st"; run_o > /dev/null

echo "== a change Apache refuses is put back whole =="
owning() (  # VERDICT CANDIDATE: a file of ours that is there and enabled, then this
    APACHE_DIR="$T/own"; RUN_SYSTEM=1; FAILED=0; APACHE_DUE=0; mkdir -p "$APACHE_DIR/conf-available" "$APACHE_DIR/conf-enabled"
    echo old > "$APACHE_DIR/conf-available/x.conf"; chmod 644 "$APACHE_DIR/conf-available/x.conf"; ln -sfn ../conf-available/x.conf "$APACHE_DIR/conf-enabled/x.conf"
    say() { :; }; warn() { :; }; apache2ctl() { return "$V"; }; V="$1"
    for f in install_file replace_file apache_accepts apache_own_conf; do eval "$(sed -n "/^$f()/,/^}/p" "$SCRIPT")"; done
    apache_own_conf x "$2"
    echo "$(cat "$APACHE_DIR/conf-enabled/x.conf" 2>/dev/null) $([ -L "$APACHE_DIR/conf-enabled/x.conf" ] && echo link) $(stat -c %a "$APACHE_DIR/conf-available/x.conf" 2>/dev/null) due=$APACHE_DUE failed=$FAILED"
)
echo new > "$T/own.new"
chk "a new text" "$(owning 0 "$T/own.new") / $(owning 1 "$T/own.new")" "new link 644 due=1 failed=0 / old link 644 due=0 failed=1"
chk "a removal" "$(owning 0 --remove) / $(owning 1 --remove)" "   due=1 failed=0 / old link 644 due=0 failed=1"
: > "$T/own.empty"
chk "no name, or an empty text, is no removal" "$(owning 0 "") / $(owning 0 "$T/own.empty")" "old link 644 due=0 failed=0 / old link 644 due=0 failed=0"

echo "== a file is replaced by a rename =="
replacing() (
    warn() { echo "WARN $*"; }; eval "$(sed -n '/^replace_file()/,/^}/p' "$SCRIPT")"
    cd "$T" && echo old > rp.real && chmod 640 rp.real && ln -sf rp.real rp.link && echo new > rp.new && exec 3< rp.real
    replace_file "$T/rp.link" "$T/rp.new"
    echo "$(cat rp.real) $(cat <&3) $(stat -c %a rp.real) $([ -L rp.link ] && echo link) $(ls -A "$T" | grep -c '^\.rp')"
)
chk "whole for whoever has it open, link and mode kept, nothing left beside it" "$(replacing)" "new old 640 link 0"

echo "== a second run changes no file =="
before="$(tree_sum "$R")"
out2="$(JOINERY_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "tree checksum unchanged" "$(tree_sum "$R")" "$before"
chk "and nothing is reported written" "$(echo "$out2" | grep -c 'wrote\|removed')" "0"

echo "== a hand-edited jail.local is left alone =="
R2="$T/edited"
mkdir -p "$R2/etc/fail2ban" "$R2/etc/apache2/conf-available"
printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n' > "$R2/etc/fail2ban/jail.conf"
{ cat "$R2/etc/fail2ban/jail.conf"; legacy_block; printf '\n[nginx-http-auth]\nenabled = true\n'; } > "$R2/etc/fail2ban/jail.local"
edited_sum="$(md5sum < "$R2/etc/fail2ban/jail.local")"
out3="$(JOINERY_HOUSEKEEPING_ROOT="$R2" bash "$SCRIPT" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "jail.local still there" "$( [ -f "$R2/etc/fail2ban/jail.local" ] && echo yes )" "yes"
chk "byte for byte" "$(md5sum < "$R2/etc/fail2ban/jail.local")" "$edited_sum"
chk "and named as hand-edited in the transcript" "$(echo "$out3" | grep -c 'hand-edited')" "1"
chk "the drop-ins are still written beside it" "$( [ -f "$R2/etc/fail2ban/jail.d/joinery-sshd.local" ] && echo yes )" "yes"
chk "and the transcript warns that it repeats [sshd] (fail2ban will refuse it)" "$(echo "$out3" | grep -c 'declares \[sshd\] more than once')" "1"

echo "== docker-prod's jail.local: jail.conf plus a hardening block in other words =="
# The tail a hand appended on docker-prod: a comment and [sshd] with a ban
# policy. Not install.sh's text, but the same shape - a copy of jail.conf
# followed by nothing but section headers, enabled and a ban policy - and the
# same defect, a second [sshd].
R8="$T/dockerprod"
mkdir -p "$R8/etc/fail2ban" "$R8/etc/apache2/conf-available"
printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n\n[apache-auth]\nport = http,https\n' > "$R8/etc/fail2ban/jail.conf"
{ cat "$R8/etc/fail2ban/jail.conf"; printf '\n# Joinery hardening\n[sshd]\nenabled = true\nbantime  = 3600\nfindtime = 600\nmaxretry = 5\n'; } > "$R8/etc/fail2ban/jail.local"
out8="$(JOINERY_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "removed" "$( [ ! -e "$R8/etc/fail2ban/jail.local" ] && echo gone )" "gone"
chk "and the transcript names what the block enabled" "$(echo "$out8" | grep -c 'removed .*jail.local: it was jail.conf with a block enabling sshd ')" "1"
chk "the sshd drop-in carries the policy instead" "$(grep -c '^\[sshd\]' "$R8/etc/fail2ban/jail.d/joinery-sshd.local")" "1"
# The same tail with one line that is not an enable/policy line is somebody's work.
R9="$T/dockerprod_edited"
mkdir -p "$R9/etc/fail2ban"
cp "$R8/etc/fail2ban/jail.conf" "$R9/etc/fail2ban/jail.conf"
{ cat "$R9/etc/fail2ban/jail.conf"; printf '\n# Joinery hardening\n[sshd]\nenabled = true\nmaxretry = 5\nignoreip = 203.0.113.7\n'; } > "$R9/etc/fail2ban/jail.local"
JOINERY_HOUSEKEEPING_ROOT="$R9" bash "$SCRIPT" >/dev/null 2>&1
chk "a block that also sets ignoreip stays" "$( [ -f "$R9/etc/fail2ban/jail.local" ] && echo yes )" "yes"
# A plain copy of jail.conf (no block appended) is also somebody's - or an older
# recipe's - and has no duplicate section; it stays.
R3="$T/plaincopy"
mkdir -p "$R3/etc/fail2ban"
printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n' > "$R3/etc/fail2ban/jail.conf"
cp "$R3/etc/fail2ban/jail.conf" "$R3/etc/fail2ban/jail.local"
JOINERY_HOUSEKEEPING_ROOT="$R3" bash "$SCRIPT" >/dev/null 2>&1
chk "a plain copy of jail.conf stays" "$( [ -f "$R3/etc/fail2ban/jail.local" ] && echo yes )" "yes"

echo "== no Apache: no apache drop-in, and a stale one is removed =="
R4="$T/noapache"
mkdir -p "$R4/etc/fail2ban/jail.d"
printf '[sshd]\nport = ssh\n' > "$R4/etc/fail2ban/jail.conf"
printf '[apache-auth]\nenabled = true\n' > "$R4/etc/fail2ban/jail.d/joinery-apache.local"
out4="$(JOINERY_HOUSEKEEPING_ROOT="$R4" bash "$SCRIPT" 2>&1)"
chk "sshd drop-in written" "$( [ -f "$R4/etc/fail2ban/jail.d/joinery-sshd.local" ] && echo yes )" "yes"
chk "apache drop-in removed" "$( [ ! -e "$R4/etc/fail2ban/jail.d/joinery-apache.local" ] && echo gone )" "gone"
chk "no conf-available written" "$( [ ! -e "$R4/etc/apache2" ] && echo none )" "none"
chk "says the remoteip step was skipped" "$(echo "$out4" | grep -c 'remoteip step skipped')" "1"

echo "== inside a container: its own gateways are internal proxies, fail2ban is the host's =="
R5="$T/container"
mkdir -p "$R5/etc/apache2/conf-available" "$R5/proc/net"
touch "$R5/.dockerenv"
# A site on its own network (node_outbound_and_transfer WP2): gateway
# 10.250.17.1 and fd00:250:17::1, as the kernel lists them.
printf 'Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\neth0\t00000000\t0111FA0A\t0003\t0\t0\t0\t00000000\t0\t0\t0\neth0\t0011FA0A\t00000000\t0001\t0\t0\t0\t00FFFFFF\t0\t0\t0\n' > "$R5/proc/net/route"
printf 'fd000250001700000000000000000000 40 00000000000000000000000000000000 00 00000000000000000000000000000000 00000100 00000001 00000000 00000001     eth0\n00000000000000000000000000000000 00 00000000000000000000000000000000 00 fd000250001700000000000000000001 00000400 00000001 00000000 00000003     eth0\n00000000000000000000000000000000 00 00000000000000000000000000000000 00 00000000000000000000000000000000 ffffffff 00000001 00000000 00200200       lo\n' > "$R5/proc/net/ipv6_route"
# The image's own list, as Dockerfile.template writes it, and one somebody wrote.
IMG="etc/apache2/mods-available/remoteip.conf"
image_list() { sed -n "/^RUN printf '%s.n' .$/,/remoteip.conf/p" "$SITE_ROOT/maintenance_scripts/install_tools/Dockerfile.template" | sed -n "s/^ *'\(RemoteIP.*\)' .$/\1/p"; }
mkdir -p "$R5/${IMG%/*}"; image_list > "$R5/$IMG"
chk "the image's list is read from its template" "$(wc -l < "$R5/$IMG")" "5"
out5="$(JOINERY_HOUSEKEEPING_ROOT="$R5" bash "$SCRIPT" 2>&1)"
chk "the image's list is emptied once this container's own gateway is in force" "$(grep -c '^RemoteIP' "$R5/$IMG")|$(echo "$out5" | grep -c 'emptied .*remoteip.conf')" "0|1"
{ image_list; echo 'RemoteIPInternalProxy 192.0.2.7'; } > "$R5/$IMG"; cp "$R5/$IMG" "$T/own_list"
JOINERY_HOUSEKEEPING_ROOT="$R5" bash "$SCRIPT" > /dev/null 2>&1
chk "a list somebody added to is left alone" "$(cmp -s "$R5/$IMG" "$T/own_list" && echo same)" "same"
chk "the network's IPv4 and IPv6 gateways and loopback are the internal proxies, nothing else" \
    "$(sed -n 's/^RemoteIPInternalProxy //p' "$R5/etc/apache2/conf-available/joinery-remoteip.conf" | paste -sd ' ')" "10.250.17.1 fd00:250:17:0:0:0:0:1 127.0.0.1"
chk "no Docker default bridge range is trusted" "$(grep -c '172\.17' "$R5/etc/apache2/conf-available/joinery-remoteip.conf")" "0"
chk "the address-selection table puts IPv6 first from a private address" \
    "$(grep -c '^label fc00::/7' "$R5/etc/gai.conf")|$(grep -c '^label ::/0 *1$' "$R5/etc/gai.conf")|$(grep -c '^label ::ffff:0:0/96 *4$' "$R5/etc/gai.conf")" "0|1|1"
chk "says which gateways it trusts" "$(echo "$out5" | grep -c 'gateway 10.250.17.1 fd00:250:17:0:0:0:0:1 internal')" "1"
R5b="$T/container_noroute"
mkdir -p "$R5b/etc/apache2/conf-available"
touch "$R5b/.dockerenv"
mkdir -p "$R5b/${IMG%/*}"; image_list > "$R5b/$IMG"
out5b="$(JOINERY_HOUSEKEEPING_ROOT="$R5b" bash "$SCRIPT" 2>&1)"
chk "a container with no route trusts only loopback, and says so" \
    "$(sed -n 's/^RemoteIPInternalProxy //p' "$R5b/etc/apache2/conf-available/joinery-remoteip.conf" | paste -sd ' ')|$(echo "$out5b" | grep -c 'no default route')" "127.0.0.1|1"
chk "  and keeps the image's list, its only way to know the host's proxy" "$(image_list | cmp -s - "$R5b/$IMG" && echo same)" "same"
chk "a bare-metal host gets no address-selection table" "$( [ ! -e "$R2/etc/gai.conf" ] && echo none )" "none"
chk "the edge ranges are trusted here too (a host that does not resolve the client appends to the chain)" "$(sed -n 's/^RemoteIPTrustedProxy //p' "$R5/etc/apache2/conf-available/joinery-remoteip.conf")" "$want_ranges"
chk "no fail2ban directory is created" "$( [ ! -e "$R5/etc/fail2ban" ] && echo none )" "none"

echo "== HTTP/2 is the visitor-facing Apache's: not a container's, and not without the event worker model =="
R5h="$T/container_event"
mkdir -p "$R5h/etc/apache2/conf-available" "$R5h/etc/apache2/mods-enabled"
touch "$R5h/.dockerenv" "$R5h/etc/apache2/mods-enabled/mpm_event.load"
out5h="$(JOINERY_HOUSEKEEPING_ROOT="$R5h" bash "$SCRIPT" 2>&1)"
chk "a container's own Apache gets the banner file too" \
    "$(readlink "$R5h/etc/apache2/conf-enabled/zz-joinery-banner.conf")" "../conf-available/zz-joinery-banner.conf"
chk "a container gets no joinery-http2.conf, written or enabled" \
    "$( [ ! -e "$R5h/etc/apache2/conf-available/joinery-http2.conf" ] && [ ! -e "$R5h/etc/apache2/conf-enabled/joinery-http2.conf" ] && echo none )" "none"
chk "and is not told a real run would enable the module" "$(echo "$out5h" | grep -c 'a2enmod http2')" "0"
chk "an Apache that runs no PHP gets no joinery-uploads.conf" "$( [ ! -e "$R5h/etc/apache2/conf-available/joinery-uploads.conf" ] && echo none )" "none"
R5u="$T/container_php"
mkdir -p "$R5u/etc/apache2/conf-available" "$R5u/etc/apache2/mods-enabled"
touch "$R5u/.dockerenv" "$R5u/etc/apache2/mods-enabled/mpm_event.load" "$R5u/etc/apache2/mods-enabled/proxy_fcgi.load"
JOINERY_HOUSEKEEPING_ROOT="$R5u" bash "$SCRIPT" >/dev/null 2>&1
chk "nor does a site container's: the Apache of its machine holds the upload" \
    "$( [ ! -e "$R5u/etc/apache2/conf-available/joinery-uploads.conf" ] && [ ! -e "$R5u/etc/systemd/system/apache2.service.d" ] && echo none )" "none"
R5p="$T/container_host"
mkdir -p "$R5p/etc/apache2/conf-available" "$R5p/etc/apache2/mods-enabled"
touch "$R5p/etc/apache2/mods-enabled/mpm_event.load" "$R5p/etc/apache2/mods-enabled/proxy_http.load"
JOINERY_HOUSEKEEPING_ROOT="$R5p" bash "$SCRIPT" >/dev/null 2>&1
chk "which does it for every request it passes on" \
    "$(grep -vE '^[[:space:]]*(#|$)' "$R5p/etc/apache2/conf-enabled/joinery-uploads.conf" | sed -n '1p;2p;$p' | paste -sd '|')" '<IfModule charset_lite_module>|<Proxy "*">|</IfModule>'
chk "with a /tmp of its own too" "$( [ -s "$R5p/etc/systemd/system/apache2.service.d/joinery-uploads.conf" ] && echo yes )" "yes"
RPF="$T/prefork"
mkdir -p "$RPF/etc/apache2/conf-available" "$RPF/etc/apache2/mods-enabled"
touch "$RPF/etc/apache2/mods-enabled/mpm_prefork.load"
out7="$(JOINERY_HOUSEKEEPING_ROOT="$RPF" bash "$SCRIPT" 2>&1)"
chk "without the event worker model nothing is written" \
    "$( [ ! -e "$RPF/etc/apache2/conf-available/joinery-http2.conf" ] && [ ! -e "$RPF/etc/apache2/conf-enabled/joinery-http2.conf" ] && echo none )" "none"
chk "and the run says why, once" "$(echo "$out7" | grep -c 'does not run the event worker model - HTTP/2 left off')" "1"

echo "== a missing range list is a failure, not a silent skip - and no Apache jail =="
# The Docker host hand run: Apache is there, no site tree is, so the range
# list is not where the script looks. Apache then logs the peer, which behind
# Cloudflare is an edge, so the Apache jails must not be enabled (they would
# ban the edge). A stale drop-in from a run that had the list is removed.
R6="$T/noranges"
mkdir -p "$R6/etc/apache2/conf-available" "$R6/etc/fail2ban/jail.d" "$T/fakesite/public_html/includes"
printf '[sshd]\nport = ssh\n' > "$R6/etc/fail2ban/jail.conf"
printf '[apache-auth]\nenabled = true\n' > "$R6/etc/fail2ban/jail.d/joinery-apache.local"
out6="$(JOINERY_HOUSEKEEPING_ROOT="$R6" bash "$SCRIPT" ignored "$T/fakesite" 2>&1)"; rc=$?
chk "exit 1" "$rc" "1"
chk "nothing written" "$( [ ! -e "$R6/etc/apache2/conf-available/joinery-remoteip.conf" ] && echo none )" "none"
chk "and the transcript names the missing file" "$(echo "$out6" | grep -c 'no Cloudflare range list')" "1"
chk "the sshd jail is still configured" "$( [ -f "$R6/etc/fail2ban/jail.d/joinery-sshd.local" ] && echo yes )" "yes"
chk "the Apache jails are not (the log would name the edge)" "$( [ ! -e "$R6/etc/fail2ban/jail.d/joinery-apache.local" ] && echo gone )" "gone"
chk "and the transcript says why" "$(echo "$out6" | grep -c 'removed jail.d/joinery-apache.local: Apache does not log the real client')" "1"

if command -v fail2ban-client >/dev/null 2>&1 && [ -d /etc/fail2ban/filter.d ]; then
    echo "== fail2ban itself parses the drop-ins (fail2ban-client -d) =="
    R7="$T/parse"
    mkdir -p "$R7/etc/apache2/conf-available"
    cp -r /etc/fail2ban "$R7/etc/fail2ban"
    rm -f "$R7/etc/fail2ban/jail.local"
    JOINERY_HOUSEKEEPING_ROOT="$R7" bash "$SCRIPT" >/dev/null 2>&1
    dump="$(fail2ban-client -c "$R7/etc/fail2ban" -d 2>&1)"; rc=$?
    chk "the configuration dumps (exit 0)" "$rc" "0"
    chk "the sshd jail is defined once with our policy" "$(echo "$dump" | grep -c "^\['set', 'sshd', 'maxretry', 3\]")" "1"
    chk "the apache jails are added on the file backend" "$(echo "$dump" | grep -cE "^\['add', 'apache-(auth|badbots|noscript|overflows)', 'auto'\]")" "4"
    lines="$T/badbots.log"
    {
        printf '%s\n' '203.0.113.1 - - [25/Dec/2026:10:00:00 +0000] "GET /a HTTP/1.1" 200 12 34 "-" "EmailCollector"'
        printf '%s\n' '203.0.113.2 - - [25/Dec/2026:10:00:00 +0000] "POST /a?q=\"x\" HTTP/2.0" 404 - "https://a.example/\\\\" "atSpider/1.0"'
        printf '%s\n' '203.0.113.3 - - [25/Dec/2026:10:00:00 +0000] "GET /a HTTP/1.1" 200 12 "-" "Mozilla/5.0"'
        printf '%s\n' '203.0.113.4 - - [25/Dec/2026:10:00:00 +0000] "GET /a HTTP/1.1" 200 12 "-" "x\" \"EmailCollector"'
        printf '%s\n' 'torn: 203.0.113.5 - - [25/Dec/2026:10:00:00 +0000] "GET /a HTTP/1.1" 200 12 "-" "EmailCollector"'
        printf '203.0.113.6 - - [25/Dec/2026:10:00:00 +0000] "GET /a HTTP/1.1" 200 12 "%s" "a"\n' "$(printf '\\"GET HTTP%.0s' {1..1600})"
    } > "$lines"
    took=$SECONDS
    found="$(timeout 20 fail2ban-regex -c "$R7/etc/fail2ban" -o "<ip>" "$lines" apache-badbots 2>/dev/null)"
    chk "the bad bot pattern names the bots and nobody else" "$(grep -oE '203\.0\.113\.[0-9]' <<< "$found" | sort -u | tr '\n' ' ')" "203.0.113.1 203.0.113.2 "
    chk "and is through a 16 KB line made to hold it up at once" "$([ $((SECONDS - took)) -le 5 ] && echo yes)" "yes"
    chk "no configuration error" "$(echo "$dump" | grep -cE '^[0-9]{4}-[0-9]{2}-[0-9]{2} .* (ERROR|CRITICAL) ')" "0"
else
    echo "== fail2ban-client not installed here: the parse check is skipped =="
fi

echo "== a site's log the running fail2ban does not read =="
U="$T/unread"; mkdir -p "$U/bin" "$U/var/www/html/one/logs" "$U/var/www/html/two/logs"
printf '#!/bin/sh\ncat "%s/$2" 2>/dev/null || exit 1\n' "$U" > "$U/bin/fail2ban-client"; chmod 755 "$U/bin/fail2ban-client"
touch "$U/var/www/html/one/logs/access.log" "$U/var/www/html/one/logs/error.log"
for j in badbots:access auth:error; do
    printf 'Current monitored log file(s):\n|- /var/log/apache2/x.log\n`- %s/var/www/html/one/logs/%s.log\n' "$U" "${j#*:}" > "$U/apache-${j%:*}"
done
unread() { PATH="$U/bin:$PATH" FS_ROOT="$U" bash -c "$(sed -n '/^f2b_unread_log() {/,/^}/p' "$SCRIPT"); f2b_unread_log"; }
chk "none, when it reads them all" "$(unread)" ""
touch "$U/var/www/html/two/logs/proxy_error.log"
chk "a site installed since is named" "$(unread)" "$U/var/www/html/two/logs/proxy_error.log"
rm "$U/apache-auth" "$U/apache-badbots"
chk "a jail that does not answer is not a reason to start it again" "$(unread)" ""

echo "== --machine ROOT: the same work, from the agent's bundle =="
BROOT="$T/bundle"
mkdir -p "$BROOT/public_html/includes" "$BROOT/maintenance_scripts/install_tools"
cp "$RANGES" "$BROOT/public_html/includes/"
R="$T/machine"
mkdir -p "$R/etc/fail2ban/jail.d" "$R/etc/apache2/conf-available" "$R/etc/apache2/conf-enabled"
printf '[DEFAULT]\nbantime = 10m\n\n[sshd]\nport = ssh\n' > "$R/etc/fail2ban/jail.conf"
{ cat "$R/etc/fail2ban/jail.conf"; legacy_block; } > "$R/etc/fail2ban/jail.local"
out="$(JOINERY_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" --machine "$BROOT" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "writes the sshd drop-in" "$( [ -f "$R/etc/fail2ban/jail.d/joinery-sshd.local" ] && echo yes )" "yes"
chk "removes the copy-and-append jail.local" "$( [ -f "$R/etc/fail2ban/jail.local" ] && echo still || echo gone )" "gone"
chk "reads the Cloudflare ranges from the bundle (no 'no Cloudflare range list' warning)" "$(printf '%s\n' "$out" | grep -c 'no Cloudflare range list')" "0"
out="$(JOINERY_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" --machine "$T/absent-root" 2>&1)"; rc=$?
chk "--machine with no such root skips, exit 0" "$rc:$(printf '%s\n' "$out" | grep -c -- '--machine needs the bundle root')" "0:1"
chk "the flag is the first argument and the root the second" "$(grep -c '^if \[\[ "\${1:-}" == "--machine" \]\]; then$' "$SCRIPT")" "1"

# A fixture machine with these PHP versions: PHP-FPM's program is what says a
# version is here, not its settings folder.
php_here() { local r="$1" v; shift; mkdir -p "$r/usr/sbin"; for v in "$@"; do : > "$r/usr/sbin/php-fpm$v"; done; }

echo "=== Host files: written when absent, never over an owner's edit ==="
RH="$T/hostfiles"
php_here "$RH" 8.1 8.3 8.5
mkdir -p "$RH/etc/apache2/mods-available" "$RH/etc/php/8.3/fpm" "$RH/etc/php/8.1/fpm" "$RH/usr/lib/php/8.3"
printf 'upload_max_filesize = 2M\nmemory_limit = 128M\n;date.timezone =\n;extension=pdo_pgsql\n' > "$RH/usr/lib/php/8.3/php.ini-production"
printf 'memory_limit = 999M\n' > "$RH/etc/php/8.1/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "mpm_event.conf absent: written" "$(grep -c '^MaxRequestWorkers       50$' "$RH/etc/apache2/mods-available/mpm_event.conf" 2>/dev/null)" "1"
chk "the journal cap absent: written" "$(grep -c '^SystemMaxUse=100M$' "$RH/etc/systemd/journald.conf.d/size-limit.conf" 2>/dev/null)" "1"
chk "php.ini absent: rebuilt from php.ini-production and tuned" "$(grep -cE '^(upload_max_filesize = 32M|date.timezone = UTC)$' "$RH/etc/php/8.3/fpm/php.ini" 2>/dev/null)" "2"
chk "the tuning leaves the PostgreSQL extensions to conf.d" "$(grep -c '^;extension=pdo_pgsql$' "$RH/etc/php/8.3/fpm/php.ini" 2>/dev/null)" "1"
chk "a php.ini that exists keeps its own settings" "$(grep -c '^memory_limit = 999M$' "$RH/etc/php/8.1/fpm/php.ini")" "1"
chk "and gains only ffi.enable = On (post-quantum sealing), upload progress off (CVE-2026-115560), no web address through a file function and a two-hour session lifetime" "$(grep -vcE '^(memory_limit = 999M|\[ffi\]|ffi\.enable = On|\[Session\]|session\.upload_progress\.enabled = Off|session\.gc_maxlifetime = 7200|\[PHP\]|allow_url_fopen = Off|)$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^ffi.enable = On$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^session.upload_progress.enabled = Off$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^session.gc_maxlifetime = 7200$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^allow_url_fopen = Off$' "$RH/etc/php/8.1/fpm/php.ini")" "0:1:1:1:1"
chk "and says the session lifetime is held" "$(printf '%s\n' "$out" | grep -c '8.1/fpm/php.ini: session.gc_maxlifetime = 7200')" "1"
chk "the rebuilt php.ini keeps sessions two hours from the tuning" "$(grep -c '^session.gc_maxlifetime = 7200$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
chk "and says so" "$(printf '%s\n' "$out" | grep -c '8.1/fpm/php.ini: ffi.enable = On')" "1"
chk "the rebuilt php.ini has ffi.enable = On from the tuning" "$(grep -c '^ffi.enable = On$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
# A new PHP version arrives with its php.ini an untouched copy of the template.
mkdir -p "$RH/etc/php/8.5/fpm" "$RH/usr/lib/php/8.5"
printf 'upload_max_filesize = 2M\nmemory_limit = 128M\n;date.timezone =\n;extension=pdo_pgsql\n' > "$RH/usr/lib/php/8.5/php.ini-production"
cp "$RH/usr/lib/php/8.5/php.ini-production" "$RH/etc/php/8.5/fpm/php.ini"
# An owner's edit on a version that has a template must survive.
printf 'upload_max_filesize = 64M\nmemory_limit = 128M\n;date.timezone =\n;extension=pdo_pgsql\n' > "$RH/etc/php/8.3/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a php.ini identical to the packaged template is tuned" "$(grep -cE '^(upload_max_filesize = 32M|date.timezone = UTC)$' "$RH/etc/php/8.5/fpm/php.ini" 2>/dev/null)" "2"
chk "and says so" "$(printf '%s\n' "$out" | grep -c 'tuned .*8.5/fpm/php.ini: it was the packaged php.ini-production')" "1"
chk "an owner's edit beside a template is never touched" "$(grep -c '^upload_max_filesize = 64M$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
before="$(tree_sum "$RH")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a second converge changes no php.ini and says nothing about one" "$( [ "$(tree_sum "$RH")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'php.ini')" "same:0"
printf 'nothing the tuning names\n' > "$RH/usr/lib/php/8.5/php.ini-production"
cp "$RH/usr/lib/php/8.5/php.ini-production" "$RH/etc/php/8.5/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a template with nothing else to tune is tuned once and then left alone (no restart a minute)" "$(printf '%s\n' "$out" | grep -c '8.5/fpm/php.ini')" "0"
# PHP's packaged 1440 s is raised in place; an owner's longer lifetime is kept.
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\n[Session]\nsession.gc_maxlifetime = 1440\n' > "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "a memory ceiling the tuning never wrote is not there to lift" "$(grep -c 'max_memory_limit' "$RH/etc/php/8.3/fpm/php.ini")" "0"
chk "session.gc_maxlifetime = 1440 is raised to 7200 in place" "$(grep -c '^session.gc_maxlifetime = 7200$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '1440' "$RH/etc/php/8.3/fpm/php.ini")" "1:0"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 86400\n' > "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "the ceiling the tuning wrote by accident is PHP's own again, and the limit stays" "$(ceiling 128M)" "memory_limit = 128M|max_memory_limit = -1"
chk "a ceiling an owner chose is kept" "$(ceiling 1G)" "memory_limit = 128M|max_memory_limit = 1G"
chk "an owner's longer session lifetime is kept" "$(grep -c '^session.gc_maxlifetime = 86400$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '7200' "$RH/etc/php/8.3/fpm/php.ini")" "1:0"
# A file function of web PHP opens no web address: On is rewritten in place,
# a commented default gains the line under it, and the command line's php.ini
# is never touched.
mkdir -p "$RH/etc/php/8.3/cli"
printf 'allow_url_fopen = On\n' > "$RH/etc/php/8.3/cli/php.ini"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 7200\nallow_url_fopen = On\nallow_url_include = Off\n' > "$RH/etc/php/8.3/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "allow_url_fopen = On is rewritten to Off in place, and nothing else moves" "$(grep -c '^allow_url_fopen = Off$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c 'allow_url_fopen = On' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '^allow_url_include = Off$' "$RH/etc/php/8.3/fpm/php.ini"):$(wc -l < "$RH/etc/php/8.3/fpm/php.ini" | tr -d ' ')" "1:0:1:6"
chk "and says so, once" "$(printf '%s\n' "$out" | grep -c '8.3/fpm/php.ini: allow_url_fopen = Off')" "1"
chk "the command line's php.ini keeps its own" "$(cat "$RH/etc/php/8.3/cli/php.ini")" "allow_url_fopen = On"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a second converge says nothing of it" "$(printf '%s\n' "$out" | grep -c 'allow_url_fopen')" "0"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 7200\n;allow_url_fopen = On\n' > "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "a commented default gains the line under it" "$(sed -n '5,6p' "$RH/etc/php/8.3/fpm/php.ini" | tr '\n' '|')" ";allow_url_fopen = On|allow_url_fopen = Off|"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 7200\nallow_url_fopen = Off\nallow_url_fopen = 1\n' > "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "a later line that turns it back on is rewritten too (PHP keeps the last)" "$(grep -c '^allow_url_fopen = Off$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c 'allow_url_fopen = 1' "$RH/etc/php/8.3/fpm/php.ini")" "2:0"
# PHP keeps the last line, and a comment after the value does not hide it.
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 7200\nallow_url_fopen = Off\nallow_url_fopen = On ; back on for the importer\n' > "$RH/etc/php/8.3/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a later On with a comment after it is not read as held, and is rewritten" "$(printf '%s\n' "$out" | grep -c '8.3/fpm/php.ini: allow_url_fopen = Off'):$(grep -c '^allow_url_fopen = Off$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -ci 'allow_url_fopen = On' "$RH/etc/php/8.3/fpm/php.ini")" "1:2:0"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 7200\nallow_url_fopen = Off ; held by the platform\n' > "$RH/etc/php/8.3/fpm/php.ini"
before="$(cksum < "$RH/etc/php/8.3/fpm/php.ini")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "an Off with a comment after it is held: nothing written, nothing said" "$( [ "$(cksum < "$RH/etc/php/8.3/fpm/php.ini")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'allow_url_fopen')" "same:0"
# An owner's file read after php.ini that turns it back on is named, never rewritten.
mkdir -p "$RH/etc/php/8.3/fpm/pool.d" "$RH/etc/php/8.3/fpm/conf.d"
printf 'allow_url_fopen = On\n' > "$RH/etc/php/8.3/fpm/conf.d/90-owner.ini"
printf 'allow_url_fopen = Off\n' > "$RH/etc/php/8.3/fpm/conf.d/91-off.ini"
printf '[www]\nphp_admin_flag[allow_url_fopen] = on\n' > "$RH/etc/php/8.3/fpm/pool.d/www.conf"
printf '[other]\n;php_admin_flag[allow_url_fopen] = on\nphp_admin_value[memory_limit] = 64M\n' > "$RH/etc/php/8.3/fpm/pool.d/other.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"; rc=$?
chk "a conf.d file and a pool that turn it back on are each named in a warning, the run does not fail, and neither file changes" "$rc:$(printf '%s\n' "$out" | grep -c 'turns allow_url_fopen back on for web PHP'):$(printf '%s\n' "$out" | grep -c 'WARNING - .*conf.d/90-owner.ini turns'):$(printf '%s\n' "$out" | grep -c 'WARNING - .*pool.d/www.conf turns'):$(cat "$RH/etc/php/8.3/fpm/conf.d/90-owner.ini")" "0:2:1:1:allow_url_fopen = On"
rm -rf "${RH:?}/etc/php/8.3/fpm/pool.d" "${RH:?}/etc/php/8.3/fpm/conf.d"
rm -rf "${RH:?}/etc/php/8.3/cli"
# A php.ini an owner set to preload, PHP's default: held at On on every converge.
printf 'upload_max_filesize = 64M\n[ffi]\nffi.enable = preload\n' > "$RH/etc/php/8.3/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "ffi.enable = preload is rewritten to On in place" "$(grep -c '^ffi.enable = On$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c 'preload' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '^upload_max_filesize = 64M$' "$RH/etc/php/8.3/fpm/php.ini")" "1:0:1"
# A php.ini that cannot be written: one warning, no claim it is On, and no
# restart a minute for a change that never landed.
printf 'upload_max_filesize = 64M\n[ffi]\nffi.enable = preload\n' > "$RH/etc/php/8.3/fpm/php.ini"
chmod 444 "$RH/etc/php/8.3/fpm/php.ini"; chmod 555 "$RH/etc/php/8.3/fpm"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chmod 755 "$RH/etc/php/8.3/fpm"; chmod 644 "$RH/etc/php/8.3/fpm/php.ini"
chk "an unwritable php.ini warns once and is not announced as On" "$(printf '%s\n' "$out" | grep -c 'could not set ffi.enable = On'):$(printf '%s\n' "$out" | grep -c '8.3/fpm/php.ini: ffi.enable = On')" "1:0"
# A symlinked php.ini is written through, and stays a symlink.
printf 'upload_max_filesize = 64M\n' > "$RH/etc/php/8.3/fpm/real.ini"
rm -f "$RH/etc/php/8.3/fpm/php.ini"; ln -s real.ini "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "a symlinked php.ini stays a symlink and its target gains ffi.enable = On" "$( [ -L "$RH/etc/php/8.3/fpm/php.ini" ] && echo link):$(grep -c '^ffi.enable = On$' "$RH/etc/php/8.3/fpm/real.ini")" "link:1"
rm -f "$RH/etc/php/8.3/fpm/php.ini" "$RH/etc/php/8.3/fpm/real.ini"
printf 'upload_max_filesize = 64M\nffi.enable = On\n' > "$RH/etc/php/8.3/fpm/php.ini"
rm -rf "${RH:?}/etc/php/8.5" "${RH:?}/usr/lib/php/8.5"
# The extension lines the tuning used to write: commented back out only where
# conf.d loads the same module, and nothing else in the file moves.
mkdir -p "$RH/etc/php/8.3/fpm/conf.d"
printf 'upload_max_filesize = 64M\nextension=pdo_pgsql\nextension=pgsql\n' > "$RH/etc/php/8.3/fpm/php.ini"
: > "$RH/etc/php/8.3/fpm/conf.d/20-pdo_pgsql.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "a php.ini loading pdo_pgsql that conf.d also loads has the line commented out" "$(grep -c '^;extension=pdo_pgsql$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
chk "pgsql, which conf.d does not load here, is left enabled" "$(grep -c '^extension=pgsql$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
chk "and the owner's own setting beside it is untouched" "$(grep -c '^upload_max_filesize = 64M$' "$RH/etc/php/8.3/fpm/php.ini")" "1"
chk "and it says so" "$(printf '%s\n' "$out" | grep -c 'stopped loading pdo_pgsql/pgsql a second time')" "1"
before="$(tree_sum "$RH")"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "a second converge changes nothing" "$( [ "$(tree_sum "$RH")" = "$before" ] && echo same)" "same"
rm -rf "${RH:?}/etc/php/8.3/fpm/conf.d"
printf 'MaxRequestWorkers 400\n' > "$RH/etc/apache2/mods-available/mpm_event.conf"
printf '[Journal]\nSystemMaxUse=2G\n' > "$RH/etc/systemd/journald.conf.d/size-limit.conf"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "an owner's mpm_event.conf survives a converge" "$(cat "$RH/etc/apache2/mods-available/mpm_event.conf")" "MaxRequestWorkers 400"
chk "an owner's journal cap survives a converge" "$(grep -c 'SystemMaxUse=2G' "$RH/etc/systemd/journald.conf.d/size-limit.conf")" "1"
rm -f "$RH/etc/php/8.1/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"; rc=$?
chk "a php.ini with no template to rebuild from is named, and does not fail the run" "$rc:$(printf '%s\n' "$out" | grep -c 'no .*php.ini-production to rebuild it from')" "0:1"
RJ="$T/journal-owner"; mkdir -p "$RJ/etc/systemd/journald.conf.d"
printf '[Journal]\nSystemMaxUse=200M\n' > "$RJ/etc/systemd/journald.conf.d/size-cap.conf"
JOINERY_HOUSEKEEPING_ROOT="$RJ" bash "$SCRIPT" >/dev/null 2>&1
chk "an owner's own journal cap under another name is respected: ours is not added" "$([ -e "$RJ/etc/systemd/journald.conf.d/size-limit.conf" ] && echo added || echo absent)" "absent"
chk "install.sh uses the same definitions" "$(grep -c 'host_files_write_mpm_event\|host_files_write_journald_limit\|host_files_tune_php_ini' "$SITE_ROOT/maintenance_scripts/install_tools/install.sh")" "3"

echo "=== certbot's renewal configs: every Apache lineage on the machine, whatever its name ==="
# specs/fleet_ubuntu_2604_postgres_upgrade.md B23: demo.getjoinery.com is no
# site's vhost file name or DOMAIN_NAME, and on a Docker host nothing rendered
# its vhost, so its lineage kept letting certbot edit the vhost.
RL="$T/renewals"; mkdir -p "$RL/etc/letsencrypt/renewal"
printf 'version = 2.9.0\n\n[renewalparams]\naccount = abc\nauthenticator = apache\ninstaller = apache\n' > "$RL/etc/letsencrypt/renewal/demo.getjoinery.com.conf"
printf 'version = 2.9.0\n\n[renewalparams]\nauthenticator = dns-cloudflare\ninstaller = None\n' > "$RL/etc/letsencrypt/renewal/dns.example.com.conf"
printf 'version = 2.9.0\n\n[renewalparams]\nauthenticator = apache\ninstaller = apache\nrenew_hook = /usr/local/bin/mine\n' > "$RL/etc/letsencrypt/renewal/mine.example.com.conf"
cp "$RL/etc/letsencrypt/renewal/dns.example.com.conf" "$T/dns.before"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RL" bash "$SCRIPT" 2>&1)"; rc=$?
chk "a lineage under a name no site carries: installer = None" "$(grep -c '^installer = None$' "$RL/etc/letsencrypt/renewal/demo.getjoinery.com.conf")" "1"
chk "with a renew_hook that reloads Apache" "$(grep -c '^renew_hook = systemctl reload apache2$' "$RL/etc/letsencrypt/renewal/demo.getjoinery.com.conf")" "1"
chk "an owner's renew_hook is kept, and only the installer changes" "$(grep -cE '^(installer = None|renew_hook = /usr/local/bin/mine)$' "$RL/etc/letsencrypt/renewal/mine.example.com.conf"):$(grep -c '^renew_hook' "$RL/etc/letsencrypt/renewal/mine.example.com.conf")" "2:1"
chk "a lineage issued another way (DNS) is not touched" "$(cmp -s "$T/dns.before" "$RL/etc/letsencrypt/renewal/dns.example.com.conf" && echo same)" "same"
chk "the run says so for each lineage it changed, and succeeds" "$rc:$(printf '%s\n' "$out" | grep -c 'housekeeping: renewal: .* says installer = None')" "0:2"
chk "the originals are kept beside them under names certbot does not read" "$(ls "$RL/etc/letsencrypt/renewal" | grep -c '\.conf\.before-render\.')" "2"
before="$(tree_sum "$RL")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RL" bash "$SCRIPT" 2>&1)"
chk "a second converge changes nothing and says nothing about renewals" "$( [ "$(tree_sum "$RL")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'renewal:')" "same:0"
chk "render_vhost.sh no longer defines or runs its own copy of the rule" "$(grep -cE '^[[:space:]]*heal_renewal_conf(\(\)| )' "$SITE_ROOT/maintenance_scripts/install_tools/render_vhost.sh")" "0"

echo "=== The kernel loads nothing a site can ask for (gvisor_site_sandbox_trial B2) ==="
RK="$T/kernel"
mkdir -p "$RK/etc/modprobe.d" "$RK/etc/sysctl.d" "$RK/etc/ufw"
# UFW's own sysctl file as Ubuntu ships it (its active lines, one commented).
cat > "$RK/etc/ufw/sysctl.conf" <<'UFW'
# Uncomment this to turn off ipv6 autoconfiguration
#net/ipv4/conf/all/log_martians=0
net/ipv4/conf/all/accept_redirects=0
net/ipv4/conf/default/accept_redirects=0
net/ipv6/conf/all/accept_redirects=0
net/ipv6/conf/default/accept_redirects=0
net/ipv4/icmp_echo_ignore_broadcasts=1
net/ipv4/icmp_ignore_bogus_error_responses=1
net/ipv4/icmp_echo_ignore_all=0
net/ipv4/conf/all/log_martians=0
net/ipv4/conf/default/log_martians=0
UFW
# What a machine has before this run: Ubuntu's own links file (it sets
# fs.protected_fifos = 1), and the settings file under its earlier name.
mkdir -p "$RK/usr/lib/sysctl.d"
printf 'fs.protected_fifos = 1\nfs.protected_hardlinks = 1\nfs.protected_regular = 2\nfs.protected_symlinks = 1\n' > "$RK/usr/lib/sysctl.d/99-protect-links.conf"
printf '# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.\nfs.protected_fifos = 2\n' > "$RK/etc/sysctl.d/90-joinery-kernel.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"; rc=$?
MP="$RK/etc/modprobe.d/joinery-rare-modules.conf"; SC="$RK/etc/sysctl.d/99-zz-joinery-kernel.conf"
KM="$RK/etc/modprobe.d/blacklist-rare-network.conf"
chk "exit 0" "$rc" "0"
chk "what a site's web user made a shared host load is never loaded: sctp, can, can_raw" \
    "$(grep -cxE 'install (sctp|can|can_raw) /bin/false' "$MP")|$(grep -cxE 'blacklist (sctp|can|can_raw)' "$MP")" "3|3"
chk "nor a server's four, nor the line disciplines n_gsm and n_hdlc" "$(grep -cxE 'install (dccp|rds|tipc|n_gsm|n_hdlc) /bin/false' "$MP")" "5"
cp "$MP" "$T/mp.full"
chk "nor TLS done in the kernel, which a socket could ask for" \
    "$(grep -cx 'install tls /bin/false' "$MP")|$(grep -cx 'blacklist tls' "$MP")" "1|1"
chk "nothing a machine here uses: no netfilter, bridge, overlay, IPsec, WireGuard, af_alg or vsock" \
    "$(grep -cE '^(install|blacklist) (nfnetlink|nf_tables|ip_tables|br_netfilter|bridge|llc|stp|overlay|veth|xfrm_user|esp4|esp6|wireguard|af_alg|af_packet|ipv6|vsock)( |$)' "$MP")" "0"
# A machine whose network card's driver is built on tls: the driver holds it.
mkdir -p "$RK/proc"
printf 'tls 155648 1 mlx5_core, Live 0x0\nmlx5_core 2097152 0 - Live 0x0\nsctp 524288 2 - Live 0x0\n' > "$RK/proc/modules"
outk="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"
chk "tls a loaded driver is built on stays loadable there, and the run names the driver" \
    "$(grep -cE '^(install|blacklist) tls( |$)' "$MP")|$(grep -c 'tls stays loadable on this machine: the loaded module mlx5_core is built on it' <<< "$outk")" "0|1"
chk "every other entry is still refused there, sctp held by sockets among them" \
    "$(grep -cx 'install sctp /bin/false' "$MP")|$(grep -c '^install ' "$MP")" "1|$(( $(grep -c '^install ' "$T/mp.full") - 1 ))"
# tls held by sockets alone (a process doing TLS in the kernel) is refused like the rest.
printf 'tls 155648 3 - Live 0x0\n' > "$RK/proc/modules"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "tls no module holds is refused, loaded or not" "$(grep -cx 'install tls /bin/false' "$MP")" "1"
rm -rf "$RK/proc"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "and the list is whole again where nothing is loaded" "$(cmp -s "$T/mp.full" "$MP" && echo same)" "same"
chk "line disciplines are refused as a class" "$(grep -cx 'dev.tty.ldisc_autoload = 0' "$SC")" "1"
chk "unprivileged BPF off; the kernel log and userfaultfd kept from unprivileged processes" \
    "$(grep -cxE 'kernel.unprivileged_bpf_disabled = 1|kernel.dmesg_restrict = 1|vm.unprivileged_userfaultfd = 0' "$SC")" "3"
chk "kernel pointers, BPF JIT, perf, ptrace, kexec, user namespaces and ASLR pinned (D1)" \
    "$(grep -cxE 'kernel.kptr_restrict = 2|net.core.bpf_jit_harden = 2|kernel.perf_event_paranoid = 4|kernel.yama.ptrace_scope = 1|kernel.kexec_load_disabled = 1|kernel.apparmor_restrict_unprivileged_userns = 1|kernel.randomize_va_space = 2' "$SC")" "7"
chk "links and files in shared directories refused to another user" \
    "$(grep -cxE 'fs.protected_symlinks = 1|fs.protected_hardlinks = 1|fs.protected_regular = 2|fs.protected_fifos = 2' "$SC")" "4"
chk "inotify instances for every site's www-data together (D4)" "$(grep -cx 'fs.inotify.max_user_instances = 2048' "$SC")" "1"
chk "kernel.modules_disabled is never set: Docker loads modules when a site's network is made" "$(grep -c 'modules_disabled' "$SC")" "0"
# At boot systemd-sysctl applies every sysctl.d file in the order of its name,
# the last to name a key winning: no file sorting after ours may overrule one.
last_setter() {
    local d
    for d in etc/sysctl.d run/sysctl.d usr/lib/sysctl.d lib/sysctl.d; do
        [ -d "$RK/$d" ] && grep -lE "^[[:space:]]*$1[[:space:]]*=" "$RK/$d"/*.conf 2>/dev/null
    done | awk -F/ '{print $NF}' | sort | tail -1
}
overruled=0
while IFS= read -r line; do
    [ "$(last_setter "${line%% = *}")" = "$(basename "$SC")" ] || overruled=$((overruled + 1))
done < <(grep -v '^#' "$SC")
chk "boot applies every kernel setting from our file last: Ubuntu's 99-protect-links.conf overrules none (B34)" "$overruled" "0"
chk "the file under its earlier name is gone, and the run says so" \
    "$([ -e "$RK/etc/sysctl.d/90-joinery-kernel.conf" ] && echo kept || echo gone)|$(grep -c 'removed .*90-joinery-kernel.conf' <<< "$out")" "gone|1"
chk "no kexec lock unit where root has not allowed kdump" "$([ -e "$RK/etc/systemd/system/joinery-kexec-lock.service" ] && echo unit || echo none)" "none"
# Only where root wrote /etc/joinery/kdump_allowed (localdev): boot leaves kexec
# open for kdump-tools, and a unit ordered after it locks kexec.
KD="$T/kdump"; cp -a "$RK" "$KD"; mkdir -p "$KD/etc/joinery"; : > "$KD/etc/joinery/kdump_allowed"
JOINERY_HOUSEKEEPING_ROOT="$KD" bash "$SCRIPT" >/dev/null 2>&1; rc=$?
KU="$KD/etc/systemd/system/joinery-kexec-lock.service"
chk "kdump allowed: exit 0, the boot file leaves kexec out and keeps every other kernel setting" \
    "$rc|$(grep -c 'kexec' "$KD/etc/sysctl.d/99-zz-joinery-kernel.conf")|$(grep -vc '^#' "$KD/etc/sysctl.d/99-zz-joinery-kernel.conf")" "0|0|15"
chk "kdump allowed: the lock unit runs after kdump-tools and sets kexec_load_disabled" \
    "$(grep -cxE 'After=kdump-tools.service|ExecStart=/usr/sbin/sysctl -q -w kernel.kexec_load_disabled=1|ConditionPathExists=/etc/joinery/kdump_allowed' "$KU")" "3"
rm -f "$KD/etc/joinery/kdump_allowed"
JOINERY_HOUSEKEEPING_ROOT="$KD" bash "$SCRIPT" >/dev/null 2>&1
chk "the file removed: the unit goes and the boot file locks kexec again" \
    "$([ -e "$KU" ] && echo unit || echo none)|$(grep -cx 'kernel.kexec_load_disabled = 1' "$KD/etc/sysctl.d/99-zz-joinery-kernel.conf")" "none|1"
SN="$RK/etc/sysctl.d/99-security.conf"
chk "the network settings are written on every machine: spoofing, redirects, source routes, SYN cookies" \
    "$(grep -cxE 'net.ipv4.conf.all.rp_filter = 2|net.ipv4.conf.all.accept_redirects = 0|net.ipv6.conf.all.accept_redirects = 0|net.ipv4.conf.all.send_redirects = 0|net.ipv4.conf.all.accept_source_route = 0|net.ipv4.tcp_syncookies = 1' "$SN")" "6"
chk "each setting once, in one file or the other" \
    "$(cat "$SC" "$SN" | grep -v '^#' | awk -F' = ' '{print $1}' | sort | uniq -d | wc -l)" "0"
chk "kmod's own file is not made where there is none" "$([ -e "$KM" ] && echo made || echo none)" "none"
UF="$RK/etc/ufw/sysctl.conf"
chk "UFW's sysctl file, applied at every firewall start, holds the pinned log_martians" \
    "$(grep -cxE 'net/ipv4/conf/(all|default)/log_martians=1' "$UF")|$(grep -cE '^net/.*log_martians=0' "$UF")" "2|0"
chk "and is otherwise as UFW shipped it: its other lines, and the commented one, untouched" \
    "$(grep -cx 'net/ipv4/icmp_ignore_bogus_error_responses=1' "$UF")|$(grep -cx '#net/ipv4/conf/all/log_martians=0' "$UF")|$(wc -l < "$UF")" "1|1|11"
out2="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"
chk "a second run leaves it alone" "$(grep -c 'pinned values into' <<< "$out2")" "0"
# The two files hold the one list the host report and multi_tenant_host.sh
# check read (_kernel_settings.sh), line for line (WP1).
( . "$SITE_ROOT/maintenance_scripts/install_tools/_kernel_settings.sh"
  printf '%s\n' "${KERNEL_SETTINGS[@]}" > "$T/ks.kernel"; printf '%s\n' "${NETWORK_SETTINGS[@]}" > "$T/ks.network" )
chk "the kernel file is the helper's kernel list, the network file its network list" \
    "$(grep -v '^#' "$SC" | cmp -s - "$T/ks.kernel" && echo same)|$(grep -v '^#' "$SN" | cmp -s - "$T/ks.network" && echo same)|$(wc -l < "$T/ks.kernel")" "same|same|16"
# A tree without the helper (a bundle missing it) writes no settings file and
# fails the run, rather than writing empty ones.
NH="$T/nohelper"; mkdir -p "$NH/maintenance_scripts" "$NH/public_html/includes" "$T/kernel_nh/etc/sysctl.d" "$T/kernel_nh/etc/modprobe.d"
cp -r "$SITE_ROOT/maintenance_scripts/install_tools" "$NH/maintenance_scripts/"
cp "$SITE_ROOT/public_html/includes/cloudflare_ip_ranges.txt" "$NH/public_html/includes/"
rm "$NH/maintenance_scripts/install_tools/_kernel_settings.sh"
out="$(JOINERY_HOUSEKEEPING_ROOT="$T/kernel_nh" bash "$NH/maintenance_scripts/install_tools/host_housekeeping.sh" 2>&1)"; rc=$?
chk "without _kernel_settings.sh: the run fails, says so, and writes neither settings file" \
    "$rc|$(grep -c '_kernel_settings.sh: the kernel and network settings were not written' <<< "$out")|$(ls "$T/kernel_nh/etc/sysctl.d" | wc -l)" "1|1|0"
chk "  nor the list of modules the kernel never loads" \
    "$(grep -c 'no list of modules the kernel never loads in .*_kernel_settings.sh: it was not written' <<< "$out")|$(ls "$T/kernel_nh/etc/modprobe.d" 2>/dev/null | grep -c rare-modules)" "1|0"
# An earlier helper beside this script: the settings, no module list. The run
# goes on past section 11, writes the settings and says the list is missing.
mkdir -p "$T/kernel_old/etc/sysctl.d" "$T/kernel_old/etc/modprobe.d"
sed -e '/^RARE_MODULES=(/,/^)/d' -e '/^RARE_UNLESS_A_MODULE_HOLDS=/d' -e '/^rare_modules_plan() {/,/^}/d' \
    "$SITE_ROOT/maintenance_scripts/install_tools/_kernel_settings.sh" > "$NH/maintenance_scripts/install_tools/_kernel_settings.sh"
out="$(JOINERY_HOUSEKEEPING_ROOT="$T/kernel_old" bash "$NH/maintenance_scripts/install_tools/host_housekeeping.sh" 2>&1)"; rc=$?
chk "a helper with no module list: the run fails saying so, writes no module file, and still writes the settings" \
    "$rc|$(grep -c 'no list of modules the kernel never loads in ' <<< "$out")|$(grep -c 'unbound variable' <<< "$out")|$(ls "$T/kernel_old/etc/modprobe.d" | grep -c rare-modules)|$(ls "$T/kernel_old/etc/sysctl.d" | grep -c joinery-kernel)" "1|1|0|0|1"
# A server's 99-security.conf as install.sh wrote it: the run writes it whole.
printf '# IP Spoofing protection\nnet.ipv4.conf.all.rp_filter = 1\n\n# Control Buffer Overflow attacks\nkernel.randomize_va_space = 2\n' > "$SN"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "a server's 99-security.conf from install.sh is written whole, ASLR now in the kernel file" \
    "$(head -1 "$SN" | grep -c '^# Written by host_housekeeping.sh')|$(grep -c 'randomize_va_space' "$SN")|$(grep -c '^net.ipv4.conf.all.rp_filter' "$SN")" "1|0|1"

# kmod's blacklist-rare-network.conf as Ubuntu 24.04 and 26.04 ship it, and
# dpkg's record of it (the checksum is what dpkg holds on both).
kmod_text() { cat <<'EOF'
# Many less commonly used network protocols have recently had various
# security flaws discovered. In an effort to reduce the scope of future
# vulnerability exploitations, they are being blacklisted here so that
# unprivileged users cannot use them by default. System owners can still
# either modify this file, or specifically modprobe any needed protocols.

# ax25
alias net-pf-3 off
# netrom
alias net-pf-6 off
# x25
alias net-pf-9 off
# rose
alias net-pf-11 off
# decnet
alias net-pf-12 off
# econet
alias net-pf-19 off
# rds
alias net-pf-21 off
# af_802154
alias net-pf-36 off
EOF
}
KMOD_MD5=8fb4b96124e461f53adceba9ca91f09a
kmod_record() {  # $1 root, $2 the checksum dpkg recorded
    mkdir -p "$1/var/lib/dpkg"
    printf 'Package: kmod\nStatus: install ok installed\nMaintainer: x\nArchitecture: amd64\nVersion: 34.2-2ubuntu2\nConffiles:\n /etc/modprobe.d/blacklist-rare-network.conf %s\nDescription: x\n' "$2" > "$1/var/lib/dpkg/status"
}
chk "the fixture is kmod's file byte for byte" "$(kmod_text | md5sum | cut -c1-32)" "$KMOD_MD5"
kmod_record "$RK" "$KMOD_MD5"
# A server's: install.sh appended its four lines, on two installs.
{ kmod_text; printf 'install dccp /bin/true\ninstall sctp /bin/true\ninstall rds /bin/true\ninstall tipc /bin/true\n%.0s' 1 2; } > "$KM"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"
chk "a server's kmod file, appended to twice by install.sh, is back as kmod shipped it, and the run says so" \
    "$(md5sum < "$KM" | cut -c1-32)|$(grep -c 'blacklist-rare-network.conf back as kmod shipped it' <<< "$out")" "$KMOD_MD5|1"
# A machine an earlier run wrote kmod's file over (host_housekeeping 1.16).
{ echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."; grep -v '^#' "$MP"; } > "$KM"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "kmod's file written over by an earlier run is back as kmod shipped it" "$(md5sum < "$KM" | cut -c1-32)" "$KMOD_MD5"
before="$(tree_sum "$RK")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"
chk "a second run changes no file and says nothing of them" \
    "$(tree_sum "$RK")|$(grep -c 'rare-modules\|blacklist-rare-network\|joinery-kernel\|99-security' <<< "$out")" "$before|0"
# An operator's own line in kmod's file, beside install.sh's: the file is theirs.
{ kmod_text; echo "install dccp /bin/true"; echo "alias net-pf-4 off"; } > "$KM"; cp "$KM" "$T/km.operator"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "an operator's own edit to kmod's file: left as it is" "$(cmp -s "$T/km.operator" "$KM" && echo same)" "same"
# A kmod that shipped another text: an earlier run's list cannot be put back, and the run says how.
kmod_record "$RK" 0123456789abcdef0123456789abcdef
{ echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."; grep -v '^#' "$MP"; } > "$KM"; cp "$KM" "$T/km.ours"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" 2>&1)"
chk "a kmod that shipped another text: the file is left, and the run names the command" \
    "$(cmp -s "$T/km.ours" "$KM" && echo same)|$(grep -c 'force-confmiss kmod' <<< "$out")" "same|1"
rm -rf "$RK/var/lib/dpkg"
JOINERY_HOUSEKEEPING_ROOT="$RK" bash "$SCRIPT" >/dev/null 2>&1
chk "no dpkg record of kmod: its file is not touched" "$(cmp -s "$T/km.ours" "$KM" && echo same)" "same"
RKC="$T/kernel-container"
mkdir -p "$RKC/etc/modprobe.d" "$RKC/etc/sysctl.d"; touch "$RKC/.dockerenv"
JOINERY_HOUSEKEEPING_ROOT="$RKC" bash "$SCRIPT" >/dev/null 2>&1
chk "in a container neither is written: the kernel is the host's" "$(ls "$RKC/etc/modprobe.d" "$RKC/etc/sysctl.d" | grep -c '\.conf$')" "0"
kmod_record "$RKC" "$KMOD_MD5"; cp "$T/km.ours" "$RKC/etc/modprobe.d/blacklist-rare-network.conf"
JOINERY_HOUSEKEEPING_ROOT="$RKC" bash "$SCRIPT" >/dev/null 2>&1
chk "nor is kmod's file touched there" "$(cmp -s "$T/km.ours" "$RKC/etc/modprobe.d/blacklist-rare-network.conf" && echo same)" "same"
chk "install.sh writes no module list of its own" "$(grep -v '^#' "$SITE_ROOT/maintenance_scripts/install_tools/install.sh" | grep -c 'modprobe\.d')" "0"
chk "nor a sysctl file of its own" "$(grep -v '^[[:space:]]*#' "$SITE_ROOT/maintenance_scripts/install_tools/install.sh" | grep -c 'sysctl\.d/')" "0"
if command -v modprobe >/dev/null 2>&1; then
    # modprobe itself, dry-run against the written list: the module is refused, not inserted.
    # Only sctp's own module counts: where its helpers (udp_tunnel, ip6_udp_tunnel) are not
    # loaded yet, the dry run lists inserting them before it reaches the refused install line.
    chk "modprobe reads it: sctp would run /bin/false, not be inserted" \
        "$(modprobe -C "$MP" -n -v sctp 2>&1 | grep -c '^install /bin/false')|$(modprobe -C "$MP" -n -v sctp 2>&1 | grep -c '^insmod .*/sctp\.ko')" "1|0"
fi

echo "=== PostgreSQL answers only locally ==="
mkpg() {  # $1 root, $2 listen_addresses, $3 pg_hba body
    mkdir -p "$1/etc/postgresql/16/main/conf.d"
    printf "data_directory = '/var/lib/postgresql/16/main'\nlisten_addresses = '%s'\ninclude_dir = 'conf.d'\n" "$2" > "$1/etc/postgresql/16/main/postgresql.conf"
    printf '%b' "$3" > "$1/etc/postgresql/16/main/pg_hba.conf"
}
LOCAL_HBA='local   all             postgres                                peer map=joinery_admin\nlocal   all             all                                     md5\nhost    all             all             127.0.0.1/32            md5\nhost    all             all             ::1/128                 md5\nlocal   replication     all                                     peer\nhost    replication     all             127.0.0.1/32            md5\n'
PG="$T/pg-local"; mkpg "$PG" localhost "$LOCAL_HBA"; cp "$PG/etc/postgresql/16/main/pg_hba.conf" "$T/pg-local.hba"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-local-site" 2>&1)"
chk "a standalone server already local keeps its rules byte for byte" "$(cmp -s "$T/pg-local.hba" "$PG/etc/postgresql/16/main/pg_hba.conf" && echo same)" "same"
chk "and gains the listen drop-in" "$(cat "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf" 2>/dev/null | tail -1)" "listen_addresses = 'localhost'"
chk "without a restart, since it was already listening on localhost" "$(printf '%s\n' "$out" | grep -c 'restarting it')" "0"
chk "a cluster with no connection logging file gets one, as the installer writes it" "$(grep -cxE "log_connections = on|log_disconnections = off|log_line_prefix = '%m \[%p\] %q%u@%d %h '" "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf" 2>/dev/null)/$(printf '%s\n' "$out" | grep -c '10-joinery-logging.conf (connections are logged')" "3/1"
printf '# mine\nlog_connections = off\n' > "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf"
out2="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-local-site" 2>&1)"
chk "a file of that name already there is an owner's: kept, and nothing said" "$(head -1 "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf")/$(printf '%s\n' "$out2" | grep -c 'joinery-logging')" "# mine/0"
rm -f "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf" "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf"
ln -s "$T/planted-new" "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf"
echo "someone's file" > "$T/planted-old"; ln -s "$T/planted-old" "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf"
out3="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-local-site" 2>&1)"
chk "a link planted in conf.d is never written through: no file made, none overwritten, and the pin's refusal is said (review F1)" "$([ -e "$T/planted-new" ] && echo made || echo none)/$(cat "$T/planted-old")/$(printf '%s\n' "$out3" | grep -c '99-joinery-local-only.conf could not be written')" "none/someone's file/1"
rm -f "$PG/etc/postgresql/16/main/conf.d/10-joinery-logging.conf" "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf"
mv "$PG/etc/postgresql/16/main/conf.d" "$T/real-confd"; ln -s "$T/real-confd" "$PG/etc/postgresql/16/main/conf.d"
out3="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-local-site" 2>&1)"
chk "nor through a conf.d that is itself a link" "$(ls "$T/real-confd" | grep -c joinery)" "0"
rm -f "$PG/etc/postgresql/16/main/conf.d"; mv "$T/real-confd" "$PG/etc/postgresql/16/main/conf.d"

PG="$T/pg-open"; mkpg "$PG" '*' 'local   all             postgres                                md5\nhost    all             all             127.0.0.1/32            md5\nhost    all             all             0.0.0.0/0               md5\nhost    all             all             ::/0                    md5\ninclude_dir extra.d\n'
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-open-site" 2>&1)"
chk "an open standalone server loses every network rule and include" "$(grep -cE '0\.0\.0\.0/0|::/0|include_dir' "$PG/etc/postgresql/16/main/pg_hba.conf")" "0"

mkdir -p "$T/tmp.left"; JOINERY_HOUSEKEEPING_ROOT="$PG" TMPDIR="$T/tmp.left" bash "$SCRIPT" > /dev/null 2>&1; TMPDIR="$T/tmp.left" run_o > /dev/null
chk "a run leaves nothing in the temporary folder" "$(ls -A "$T/tmp.left" | wc -l)" "0"
chk "and keeps its local and loopback rules" "$(grep -cE '^(local|host +all +all +127\.0\.0\.1/32)' "$PG/etc/postgresql/16/main/pg_hba.conf")" "2"
chk "the original is kept beside it" "$(grep -c '0\.0\.0\.0/0' "$PG/etc/postgresql/16/main/pg_hba.conf.pre-local-only")" "1"
chk "and PostgreSQL is restarted onto localhost" "$(printf '%s\n' "$out" | grep -c "was listening on '\*': restarting it on localhost only")" "1"
# The settings folder is the database user's: a link planted in it is never
# read or written through (review F1 of 2026-12-21, B15).
PGL="$T/pg-link"; mkpg "$PGL" '*' 'local   all             postgres                                md5\nhost    all             all             0.0.0.0/0               md5\n'
echo "a secret" > "$T/hba-secret"; echo "someone's file" > "$T/hba-victim"
ln -s "$T/hba-victim" "$PGL/etc/postgresql/16/main/pg_hba.conf.pre-local-only"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PGL" bash "$SCRIPT" x "$T/pg-link-site" 2>&1)"
chk "a link where the original would be kept is not written through, and the rules are still made local" "$(cat "$T/hba-victim")/$(grep -c '0\.0\.0\.0/0' "$PGL/etc/postgresql/16/main/pg_hba.conf")" "someone's file/0"
rm -f "$PGL/etc/postgresql/16/main/pg_hba.conf" "$PGL/etc/postgresql/16/main/pg_hba.conf.pre-local-only"; ln -s "$T/hba-secret" "$PGL/etc/postgresql/16/main/pg_hba.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PGL" bash "$SCRIPT" x "$T/pg-link-site" 2>&1)"
chk "a link in pg_hba.conf's place is not read, not written, and said" "$(cat "$T/hba-secret")/$(ls "$PGL/etc/postgresql/16/main" | grep -c pre-local-only)/$(printf '%s\n' "$out" | grep -c 'pg_hba.conf could not be read')" "a secret/0/1"
# The helpers themselves (_host_files.sh): the account and the refusal come
# from the whole path, not the last folder (review F1, F6, F7 of 2026-12-21).
(
    . "$(dirname "$SCRIPT")/_host_files.sh"
    H="$T/owner-helpers"; mkdir -p "$H/etc/postgresql/16/real-main/conf.d" "$H/elsewhere/conf.d"
    echo "another service's" > "$H/elsewhere/conf.d/keep.conf"
    ln -s "$H/elsewhere" "$H/etc/postgresql/16/main"
    echo x | host_files_owner_write "$H/etc/postgresql/16/main/conf.d/20-joinery-memory.conf"; w=$?
    host_files_owner_read "$H/etc/postgresql/16/main/conf.d/keep.conf" >/dev/null 2>&1; r=$?
    host_files_owner_remove "$H/etc/postgresql/16/main/conf.d/keep.conf"; d=$?
    echo "$w/$r/$d/$(ls "$H/elsewhere/conf.d" | tr '\n' ' ')" > "$T/owner-helpers.linked"
    mkdir "$H/etc/postgresql/16/real-main/conf.d/in-the-way.conf"
    echo x | host_files_owner_write "$H/etc/postgresql/16/real-main/conf.d/in-the-way.conf"; echo "$?/$(ls "$H/etc/postgresql/16/real-main/conf.d/in-the-way.conf" | wc -l)" > "$T/owner-helpers.folder"
    echo text | host_files_owner_write "$H/etc/postgresql/16/real-main/new.d/a.conf" 640
    echo "$?/$(host_files_owner_read "$H/etc/postgresql/16/real-main/new.d/a.conf")/$(stat -c %a "$H/etc/postgresql/16/real-main/new.d" "$H/etc/postgresql/16/real-main/new.d/a.conf" | tr '\n' ' ')" > "$T/owner-helpers.plain"
    host_files_owner_remove "$H/etc/postgresql/16/real-main/new.d/a.conf"; echo "$?/$(ls "$H/etc/postgresql/16/real-main/new.d" | wc -l)" > "$T/owner-helpers.removed"
)
chk "a cluster folder that is a link: nothing is written, read or removed through it" "$(cat "$T/owner-helpers.linked")" "1/1/1/keep.conf "
chk "a folder in the file's place is refused, and nothing is moved into it" "$(cat "$T/owner-helpers.folder")" "1/0"
chk "a plain path: the folder is made 755, the file written at its mode and read back" "$(cat "$T/owner-helpers.plain")" "0/text/755 640 "
chk "and removed" "$(cat "$T/owner-helpers.removed")" "0/0"

echo "=== root signs in to PostgreSQL by peer (10d2) ==="
SCRAM_HBA='local   all             postgres                                scram-sha-256\nlocal   all             all                                     scram-sha-256\nhost    all             all             127.0.0.1/32            scram-sha-256\n'
mkcfg() {  # $1 root, $2 site, $3 dbusername, $4 dbpassword, $5 dbusername_test, $6 dbpassword_test
    mkdir -p "$1/var/www/html/$2/config"
    printf "<?php\n\$this->settings['dbusername'] = '%s';\n\$this->settings['dbpassword'] = '%s';\n\$this->settings['dbusername_test'] = '%s';\n\$this->settings['dbpassword_test'] = '%s';\n" "$3" "$4" "$5" "$6" > "$1/var/www/html/$2/config/Globalvars_site.php"
}
PG="$T/pg-peer"; mkpg "$PG" localhost "$SCRAM_HBA"; mkcfg "$PG" s1 joinery_s1 pw joinery_s1 pw
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-peer-site" 2>&1)"
chk "every site on its own role: the local postgres line becomes peer through the map" \
    "$(awk '$1=="local" && $3=="postgres" {print $4, $5}' "$PG/etc/postgresql/16/main/pg_hba.conf")" "peer map=joinery_admin"
chk "the map lets root and the postgres user act as postgres, nobody else" \
    "$(grep -v '^#' "$PG/etc/postgresql/16/main/pg_ident.conf" | awk 'NF {print $1, $2, $3}' | sort | tr '\n' ',')" "joinery_admin postgres postgres,joinery_admin root postgres,"
chk "and the other local line is left alone" "$(grep -c '^local   all             all                                     scram-sha-256' "$PG/etc/postgresql/16/main/pg_hba.conf")" "1"
cp "$PG/etc/postgresql/16/main/pg_hba.conf" "$T/pg-peer.hba"; cp "$PG/etc/postgresql/16/main/pg_ident.conf" "$T/pg-peer.ident"
JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-peer-site" >/dev/null 2>&1
chk "a second run changes nothing" "$(cmp -s "$T/pg-peer.hba" "$PG/etc/postgresql/16/main/pg_hba.conf" && cmp -s "$T/pg-peer.ident" "$PG/etc/postgresql/16/main/pg_ident.conf" && echo same)" "same"
PG="$T/pg-held"; mkpg "$PG" localhost "$SCRAM_HBA"; mkcfg "$PG" s1 joinery_s1 pw postgres secret
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-held-site" 2>&1)"
chk "a site whose test pair still signs in as postgres with a password keeps the line" \
    "$(awk '$1=="local" && $3=="postgres" {print $4}' "$PG/etc/postgresql/16/main/pg_hba.conf")" "scram-sha-256"
chk "and is named, with the way out" "$(printf '%s\n' "$out" | grep -c 's1/config/Globalvars_site.php still signs in to PostgreSQL as postgres.*site_db_role.sh')" "1"
chk "the map is written anyway: it does nothing until a line names it" "$(grep -c 'joinery-admin-map' "$PG/etc/postgresql/16/main/pg_ident.conf")" "2"
PG="$T/pg-empty"; mkpg "$PG" localhost "$SCRAM_HBA"; mkcfg "$PG" s1 postgres '' postgres ''
JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-empty-site" >/dev/null 2>&1
chk "a config naming postgres with no password holds nothing back" \
    "$(awk '$1=="local" && $3=="postgres" {print $4}' "$PG/etc/postgresql/16/main/pg_hba.conf")" "peer"

# The developer's map line, on a box where sck_developer_tree answers before
# loading _tree_trust.sh (the publishing box, by its signing key): 10d2 must
# load the owner lookup itself, or the account is empty and the line goes.
mkdir -p "$T/pg-dev-tools"
printf 'joinery_tree_owner_record() { echo "%s"; }\n' "$(id -un)" > "$T/pg-dev-tools/_tree_trust.sh"
PGDEV="$(sed -n '/^    pg_map_account=""$/,/^    pg_held=/p' "$SCRIPT" | sed '$d')"
dev_acct="$( unset -f joinery_tree_owner_record 2>/dev/null
    SCRIPT_DIR="$T/pg-dev-tools"; SITE_ROOT="$T/pg-dev-site"; IN_CONTAINER=0
    sck_developer_tree() { return 0; }
    pg_map_account_ok() { [ -n "$1" ]; }
    eval "$PGDEV"; echo "${pg_map_account}" )"
chk "10d2 finds the developer's account though sck_developer_tree did not load the lookup" "$dev_acct" "$(id -un)"

PG="$T/pg-ctr"; mkpg "$PG" '*' 'local   all             postgres                                md5\nlocal   all             all                                     md5\nhost    all             all             127.0.0.1/32            md5\nhost    all             all             0.0.0.0/0               md5\nhost    all             all             ::1/128                 md5\n# joinery-local-only: declared in config/postgres_access.conf\nhost    scrolldaddy     scrolldaddy_reader 192.168.206.21/32       md5\n'
touch "$PG/.dockerenv"; mkdir -p "$PG/proc/net" "$T/pg-ctr-site/config"
printf 'Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\neth0\t00000000\t010011AC\t0003\t0\t0\t0\t00000000\t0\t0\t0\n' > "$PG/proc/net/route"
# The file a site used to declare a network reader in: left behind, it is read by nothing.
printf 'host scrolldaddy scrolldaddy_reader 192.168.206.21/32 md5\npublish 192.168.206.198\n' > "$T/pg-ctr-site/config/postgres_access.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-ctr-site" 2>&1)"
HBA="$PG/etc/postgresql/16/main/pg_hba.conf"
chk "a container loses the network-wide rule" "$(grep -c '0\.0\.0\.0/0' "$HBA")" "0"
chk "and admits the Docker host, its gateway, with the image's own method" "$(grep -cE '^host +all +all +172\.17\.0\.1/32 +md5$' "$HBA")" "1"
chk "and nothing else from the network: a once-declared reader line is removed" "$(grep -c 'scrolldaddy_reader\|declared' "$HBA")" "0"
chk "a leftover postgres_access.conf is not read, and is named once" "$(printf '%s\n' "$out" | grep -c 'postgres_access.conf is not read')" "1"
chk "the container keeps listening on its interface (how the host reaches it)" "$([ -e "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf" ] && echo pinned || echo untouched)" "untouched"
before="$(tree_sum "$PG")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-ctr-site" 2>&1)"
chk "a second start changes nothing" "$( [ "$(tree_sum "$PG")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'answers only locally now')" "same:0"
# A Podman container an earlier run took for a standalone server: its pin goes.
PP="$T/pg-podman"; mkpg "$PP" '*' 'local   all             all                                     md5\nhost    all             all             127.0.0.1/32            md5\n'
mkdir -p "$PP/run" "$PP/proc/net" "$T/pg-podman-site/config"; touch "$PP/run/.containerenv"
cp "$PG/proc/net/route" "$PP/proc/net/route"
printf '# Managed by host_housekeeping.sh: PostgreSQL answers only locally.\nlisten_addresses = '"'"'localhost'"'"'\n' > "$PP/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PP" bash "$SCRIPT" x "$T/pg-podman-site" 2>&1)"
chk "a container's leftover listen pin is removed, and said" "$([ -e "$PP/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf" ] && echo pinned || echo gone):$(printf '%s\n' "$out" | grep -c "a standalone server's pin, from this container")" "gone:1"
chk "and its gateway is admitted" "$(grep -cE '^host +all +all +172\.17\.0\.1/32 +md5$' "$PP/etc/postgresql/16/main/pg_hba.conf")" "1"
printf 'listen_addresses = '"'"'localhost'"'"'\n' > "$PP/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PP" bash "$SCRIPT" x "$T/pg-podman-site" 2>&1)"
chk "a file of that name this script did not write is left alone" "$([ -e "$PP/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf" ] && echo kept || echo gone)" "kept"

rm -f "$PG/proc/net/route"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-ctr-site" 2>&1)"
chk "no default route: the host is not admitted, and says so" "$(grep -c '172\.17\.0\.1' "$HBA"):$(printf '%s\n' "$out" | grep -c 'so the Docker host is not admitted')" "0:1"

# Dev's own shape: postgresql.conf says '*', ALTER SYSTEM says localhost - the
# running server is local already, so nothing restarts.
PG="$T/pg-auto-local"; mkpg "$PG" '*' "$LOCAL_HBA"; mkdir -p "$PG/var/lib/postgresql/16/main"
printf "listen_addresses = 'localhost'\n" > "$PG/var/lib/postgresql/16/main/postgresql.auto.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-auto-local-site" 2>&1)"
chk "ALTER SYSTEM already saying localhost: drop-in written, no restart, no warning" "$([ -f "$PG/etc/postgresql/16/main/conf.d/99-joinery-local-only.conf" ] && echo written):$(printf '%s\n' "$out" | grep -c 'restarting it'):$(printf '%s\n' "$out" | grep -c 'ALTER SYSTEM set')" "written:0:0"
PG="$T/pg-auto-open"; mkpg "$PG" localhost "$LOCAL_HBA"; mkdir -p "$PG/var/lib/postgresql/16/main"
printf "listen_addresses = '*'\n" > "$PG/var/lib/postgresql/16/main/postgresql.auto.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-auto-open-site" 2>&1)"; rc=$?
chk "ALTER SYSTEM saying '*' outranks the drop-in: named, and the run fails" "$rc:$(printf '%s\n' "$out" | grep -c "ALTER SYSTEM set listen_addresses = '\*'")" "1:1"

PG="$T/pg-bm-access"; mkpg "$PG" localhost "$LOCAL_HBA"; mkdir -p "$T/pg-bm-site/config"
printf 'host scrolldaddy scrolldaddy_reader 192.168.206.21/32 md5\n' > "$T/pg-bm-site/config/postgres_access.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-bm-site" 2>&1)"
chk "a standalone server does not read an access file either, and names it once" "$(grep -c scrolldaddy_reader "$PG/etc/postgresql/16/main/pg_hba.conf"):$(printf '%s\n' "$out" | grep -c 'postgres_access.conf is not read')" "0:1"

echo "=== Automatic updates reach the platform's outside repositories ==="
AR="$T/apt"; mkdir -p "$AR/etc/apt/apt.conf.d" "$AR/etc/apt/sources.list.d"
AF="$AR/etc/apt/apt.conf.d/51joinery-platform-repos"
printf 'deb http://archive.ubuntu.com/ubuntu noble main\n' > "$AR/etc/apt/sources.list"
printf 'deb [arch=amd64] https://download.docker.com/linux/ubuntu noble stable\n' > "$AR/etc/apt/sources.list.d/docker.list"
printf '# deb https://apt.postgresql.org/pub/repos/apt noble-pgdg main\n' > "$AR/etc/apt/sources.list.d/old-pgdg.list"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AR" bash "$SCRIPT" x "$T/apt-site" 2>&1)"
chk "Ubuntu's own, Docker's and a commented-out line: no drop-in" "$([ -e "$AF" ] && echo written || echo none)" "none"
printf 'Types: deb\nURIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/\nSuites: noble\nComponents: main\n' > "$AR/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AR" bash "$SCRIPT" x "$T/apt-site" 2>&1)"
chk "the ondrej PHP repository: its origin is named, and nothing else" "$(grep -c '^    "' "$AF" 2>/dev/null):$(grep -c '"LP-PPA-ondrej-php:${distro_codename}";' "$AF" 2>/dev/null)" "1:1"
chk "and the run says so" "$(printf '%s\n' "$out" | grep -c 'automatic updates include LP-PPA-ondrej-php')" "1"
printf 'Types: deb\nURIs: https://apt.postgresql.org/pub/repos/apt\nSuites: noble-pgdg\nComponents: main\n' > "$AR/etc/apt/sources.list.d/pgdg.sources"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AR" bash "$SCRIPT" x "$T/apt-site" 2>&1)"
chk "and apt.postgresql.org beside it; Docker is never named" "$(grep -c '"apt.postgresql.org:${distro_codename}-pgdg";' "$AF"):$(grep -c '^    "' "$AF"):$(grep -c '"Docker:' "$AF")" "1:2:0"
if command -v apt-config >/dev/null 2>&1; then
    # apt reads the drop-in alone: without Dir::Etc pointing away from /etc,
    # apt-config merges the box's own apt.conf.d, and a box that already carries
    # the real drop-in (every box this has run on) counts an origin twice.
    mkdir -p "$AR/noparts"
    printf 'Dir::Etc::parts "%s";\nDir::Etc::main "%s";\n' "$AR/noparts" "$AR/nomain.conf" > "$AR/apt-isolated.conf"
    merged="$(APT_CONFIG="$AR/apt-isolated.conf" apt-config -c "$AF" dump Unattended-Upgrade::Allowed-Origins 2>/dev/null)"
    chk "apt reads the drop-in: both origins are on its allowed list" "$(printf '%s\n' "$merged" | grep -cE 'Allowed-Origins:: "(LP-PPA-ondrej-php:\$\{distro_codename\}|apt\.postgresql\.org:\$\{distro_codename\}-pgdg)";')" "2"
fi
before="$(tree_sum "$AR")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AR" bash "$SCRIPT" x "$T/apt-site" 2>&1)"
chk "a second converge changes nothing and says nothing" "$( [ "$(tree_sum "$AR")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c '51joinery-platform-repos')" "same:0"
rm -f "$AR/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources" "$AR/etc/apt/sources.list.d/pgdg.sources"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AR" bash "$SCRIPT" x "$T/apt-site" 2>&1)"
chk "both repositories gone: the drop-in is removed, and the run says so" "$([ -e "$AF" ] && echo kept || echo removed):$(printf '%s\n' "$out" | grep -c 'removed .*51joinery-platform-repos')" "removed:1"
echo "=== Docker's fixes come with the night's updates: live-restore on, pinned to its series ==="
DR="$T/apt-docker"; mkdir -p "$DR/etc/apt/apt.conf.d" "$DR/etc/apt/sources.list.d" "$DR/var/lib/dpkg" "$DR/etc/docker"
DF="$DR/etc/apt/apt.conf.d/51joinery-platform-repos"; DP="$DR/etc/apt/preferences.d/joinery-docker-series.pref"
printf 'Types: deb\nURIs: https://download.docker.com/linux/ubuntu\nSuites: resolute\nComponents: stable\n' > "$DR/etc/apt/sources.list.d/docker.sources"
printf 'Package: containerd.io\nStatus: install ok installed\nVersion: 2.4.2-4~ubuntu.26.04~resolute\n\nPackage: docker-ce\nStatus: deinstall ok config-files\nVersion: 5:29.9.1-1~ubuntu.26.04~resolute\n' > "$DR/var/lib/dpkg/status"
printf '{\n  "data-root": "/srv/joinery/docker"\n}\n' > "$DR/etc/docker/daemon.json"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"
chk "Docker's repository with the engine not installed: no pin, no origin, daemon.json untouched" \
    "$([ -e "$DP" ] && echo pin || echo nopin):$([ -e "$DF" ] && echo origin || echo none):$(grep -c live-restore "$DR/etc/docker/daemon.json")" "nopin:none:0"
printf 'Package: containerd.io\nStatus: install ok installed\nVersion: 2.4.2-4~ubuntu.26.04~resolute\n\nPackage: docker-ce\nStatus: install ok installed\nVersion: 5:29.10.1-1~ubuntu.26.04~resolute\n' > "$DR/var/lib/dpkg/status"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"
chk "the engine installed: live-restore written, the data root kept" \
    "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("live-restore"), d.get("data-root"))' "$DR/etc/docker/daemon.json")" "True /srv/joinery/docker"
chk "the engine is pinned to its series, containerd.io is not" \
    "$(sed -n 's/^Package: //p' "$DP")|$(sed -n 's/^Pin: //p' "$DP")|$(sed -n 's/^Pin-Priority: //p' "$DP")" "docker-ce docker-ce-cli docker-ce-rootless-extras|version 5:29.10.*|990"
chk "and Docker's origin is named, as the only one" "$(grep -c '"Docker:${distro_codename}";' "$DF"):$(grep -c '^    "' "$DF")" "1:1"
chk "and the run says all three" "$(printf '%s\n' "$out" | grep -cE 'live-restore to|stay within 29\.10|automatic updates include Docker')" "3"
if command -v apt-cache >/dev/null 2>&1; then
    # apt reads the pin: an empty status and lists, just the preferences file.
    mkdir -p "$DR/aptstate/lists/partial" "$DR/aptcache"
    : > "$DR/aptstate/status"
    chk "apt parses the pin file" "$(apt-cache -o Dir::State="$DR/aptstate" -o Dir::State::status="$DR/aptstate/status" -o Dir::Cache="$DR/aptcache" -o Dir::Etc::sourcelist=/dev/null -o Dir::Etc::sourceparts="$DR/none" -o Dir::Etc::preferences="$DP" -o Dir::Etc::preferencesparts="$DR/none" policy 2>&1 | grep -ci 'error\|E:')" "0"
fi
before="$(tree_sum "$DR")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"
chk "a second converge changes nothing and says nothing of Docker" "$( [ "$(tree_sum "$DR")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -cE 'live-restore|joinery-docker-series|include Docker')" "same:0"
sed -i 's/5:29\.10\.1/5:29.11.0/' "$DR/var/lib/dpkg/status"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"
chk "a person moved to 29.11: the next run pins 29.11" "$(sed -n 's/^Pin: //p' "$DP")" "version 5:29.11.*"
printf '[1, 2]\n' > "$DR/etc/docker/daemon.json"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"; rc=$?
chk "a daemon.json that is not an object: left as it was, Docker's origin dropped, the run fails" \
    "$(cat "$DR/etc/docker/daemon.json"):$([ -e "$DF" ] && echo origin || echo none):$([ "$rc" -ne 0 ] && echo failed || echo ok)" "[1, 2]:none:failed"
chk "and says why" "$(printf '%s\n' "$out" | grep -c 'live-restore could not be written')" "1"
rm -f "$DR/etc/apt/sources.list.d/docker.sources"
printf '{}\n' > "$DR/etc/docker/daemon.json"
out="$(JOINERY_HOUSEKEEPING_ROOT="$DR" bash "$SCRIPT" x "$T/dr-site" 2>&1)"
chk "Docker's repository gone: the pin goes, and the run says so" "$([ -e "$DP" ] && echo kept || echo removed):$(printf '%s\n' "$out" | grep -c 'removed .*joinery-docker-series.pref')" "removed:1"
AC="$T/apt-ctr"; mkdir -p "$AC/etc/apt/apt.conf.d" "$AC/etc/apt/sources.list.d"; touch "$AC/.dockerenv"
printf 'deb https://apt.postgresql.org/pub/repos/apt noble-pgdg main\n' > "$AC/etc/apt/sources.list.d/pgdg.list"
out="$(JOINERY_HOUSEKEEPING_ROOT="$AC" bash "$SCRIPT" x "$T/apt-ctr-site" 2>&1)"
chk "a container is left alone: its image is rebuilt, not updated" "$([ -e "$AC/etc/apt/apt.conf.d/51joinery-platform-repos" ] && echo written || echo none)" "none"

echo "=== An automatic update never restarts the agent mid-job ==="
NR="$T/nr"; mkdir -p "$NR/etc/needrestart/conf.d"
NF="$NR/etc/needrestart/conf.d/joinery-agent.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$NR" bash "$SCRIPT" x "$T/nr-site" 2>&1)"
chk "needrestart is told to leave the agent alone, and the run says so" "$(grep -c '^\$nrconf{override_rc}{qr(^joinery-agent\\.service\$)} = 0;$' "$NF" 2>/dev/null):$(printf '%s\n' "$out" | grep -c 'automatic updates no longer restart the agent')" "1:1"
if command -v perl >/dev/null 2>&1; then
    chk "and Perl reads it as needrestart does: the agent's unit, set to 0" \
        "$(perl -e 'our %nrconf; do $ARGV[0]; die $@ if $@; my ($k) = keys %{$nrconf{override_rc}}; print(("joinery-agent.service" =~ $k ? "match" : "nomatch") . ":" . $nrconf{override_rc}{$k})' "$NF" 2>&1)" "match:0"
fi
before="$(tree_sum "$NR")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$NR" bash "$SCRIPT" x "$T/nr-site" 2>&1)"
chk "a second converge changes nothing and says nothing" "$( [ "$(tree_sum "$NR")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'joinery-agent.conf')" "same:0"
NN="$T/nr-none"; mkdir -p "$NN/etc"
out="$(JOINERY_HOUSEKEEPING_ROOT="$NN" bash "$SCRIPT" x "$T/nr-none-site" 2>&1)"
chk "a machine without needrestart gets nothing" "$([ -e "$NN/etc/needrestart" ] && echo made || echo none)" "none"
NC="$T/nr-ctr"; mkdir -p "$NC/etc/needrestart/conf.d"; touch "$NC/.dockerenv"
out="$(JOINERY_HOUSEKEEPING_ROOT="$NC" bash "$SCRIPT" x "$T/nr-ctr-site" 2>&1)"
chk "a container gets nothing: its image is rebuilt, not updated" "$([ -e "$NC/etc/needrestart/conf.d/joinery-agent.conf" ] && echo written || echo none)" "none"

echo "=== One process ended for want of memory does not end its service ==="
OM="$T/oom"; OU="$OM/etc/systemd/system"; mkdir -p "$OM/usr/lib/systemd/system" "$OU"
for u in postgresql@ postfix php8.5-fpm apache2; do printf '[Service]\nExecStart=/bin/true\n' > "$OM/usr/lib/systemd/system/$u.service"; done
printf '[Service]\nExecStart=/bin/true\nRestart=always\n' > "$OU/joinery-agent.service"
out="$(JOINERY_HOUSEKEEPING_ROOT="$OM" bash "$SCRIPT" x "$T/oom-site" 2>&1)"
oomf() { cat "$OU/$1.service.d/joinery-oom.conf" 2>/dev/null; }
chk "PostgreSQL, Postfix, PHP and the agent go on when one of their processes is ended" \
    "$(for u in postgresql@ postfix php8.5-fpm joinery-agent; do oomf "$u" | grep -cx 'OOMPolicy=continue'; done | tr '\n' ' ')" "1 1 1 1 "
chk "the run says so, once each" "$(printf '%s\n' "$out" | grep -c 'no longer stops it')" "4"
chk "PostgreSQL and Postfix start again when they fail, less and less often" \
    "$(for u in postgresql@ postfix; do oomf "$u" | grep -E '^Restart' | tr '\n' ' '; done)" \
    "Restart=on-failure RestartSec=5s RestartSteps=5 RestartMaxDelaySec=1min Restart=on-failure RestartSec=5s RestartSteps=5 RestartMaxDelaySec=1min "
chk "PHP and the agent keep the Restart they have" "$(for u in php8.5-fpm joinery-agent; do oomf "$u" | grep -c '^Restart'; done | tr '\n' ' ')" "0 0 "
chk "Apache, whose own unit says it, gets no file" "$([ -e "$OU/apache2.service.d/joinery-oom.conf" ] && echo written || echo none)" "none"
if command -v systemd-analyze >/dev/null 2>&1; then
    mkdir -p "$T/oomv/x.service.d"; printf '[Service]\nType=forking\nExecStart=/bin/true\n' > "$T/oomv/x.service"; oomf postgresql@ > "$T/oomv/x.service.d/joinery-oom.conf"
    # A run started by cron has no runtime folder, and without one systemd-analyze reads no file at all.
    mkdir -p "$T/oomv-run"
    chk "systemd reads every line of it" "$(XDG_RUNTIME_DIR="$T/oomv-run" SYSTEMD_UNIT_PATH="$T/oomv:" systemd-analyze --user verify "$T/oomv/x.service" 2>&1 | grep -c 'joinery-oom.conf')" "0"
    echo 'NoSuchSetting=1' >> "$T/oomv/x.service.d/joinery-oom.conf"
    chk "and would name one it does not know" "$(XDG_RUNTIME_DIR="$T/oomv-run" SYSTEMD_UNIT_PATH="$T/oomv:" systemd-analyze --user verify "$T/oomv/x.service" 2>&1 | grep -c 'joinery-oom.conf')" "1"
fi
before="$(tree_sum "$OM")"
out="$(JOINERY_HOUSEKEEPING_ROOT="$OM" bash "$SCRIPT" x "$T/oom-site" 2>&1)"
chk "a second converge changes nothing and says nothing" "$( [ "$(tree_sum "$OM")" = "$before" ] && echo same):$(printf '%s\n' "$out" | grep -c 'joinery-oom.conf')" "same:0"
echo 'OOMPolicy=stop' > "$OU/postfix.service.d/joinery-oom.conf"; mv "$OM/usr/lib/systemd/system/php8.5-fpm.service" "$OM/usr/lib/systemd/system/php8.6-fpm.service"
touch "$OU/postgresql@.service.d/other.conf"; rm "$OM/usr/lib/systemd/system/postgresql@.service"
JOINERY_HOUSEKEEPING_ROOT="$OM" bash "$SCRIPT" x "$T/oom-site" > /dev/null 2>&1
chk "an edited file is written again, and a new PHP version has its own" "$(oomf postfix | grep -cx 'OOMPolicy=continue'):$(oomf php8.6-fpm | grep -cx 'OOMPolicy=continue')" "1:1"
chk "a service that is gone takes its file with it, and nobody else's" "$([ -e "$OU/php8.5-fpm.service.d" ] && echo kept || echo gone):$(ls "$OU/postgresql@.service.d" | tr '\n' ' ')" "gone:other.conf "
ON="$T/oom-ctr"; mkdir -p "$ON/usr/lib/systemd/system"; touch "$ON/.dockerenv"; printf '[Service]\n' > "$ON/usr/lib/systemd/system/postgresql@.service"
JOINERY_HOUSEKEEPING_ROOT="$ON" bash "$SCRIPT" x "$T/oom-ctr-site" > /dev/null 2>&1
chk "a container gets nothing: it has no systemd to read it" "$([ -e "$ON/etc/systemd/system/postgresql@.service.d" ] && echo written || echo none)" "none"

# Postfix's queue: a container whose Postfix never started has none, and
# sendmail waits on it forever.
PQ="$T/postfix-ctr"; mkdir -p "$PQ/etc/postfix" "$PQ/usr/sbin" "$PQ/var/spool/postfix/dev"; touch "$PQ/.dockerenv" "$PQ/etc/postfix/main.cf"
printf '#!/bin/sh\n' > "$PQ/usr/sbin/postdrop"; chmod 755 "$PQ/usr/sbin/postdrop"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PQ" bash "$SCRIPT" x "$T/postfix-site" 2>&1)"
chk "Postfix installed with no queue: the run names it" "$(printf '%s\n' "$out" | grep -c "Postfix's queue is missing")" "1"
mkdir -p "$PQ/var/spool/postfix/maildrop"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PQ" bash "$SCRIPT" x "$T/postfix-site" 2>&1)"
chk "a queue in place: nothing said" "$(printf '%s\n' "$out" | grep -c "Postfix's queue")" "0"
rm -rf "$PQ/var/spool/postfix/maildrop" "$PQ/etc/postfix/main.cf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PQ" bash "$SCRIPT" x "$T/postfix-site" 2>&1)"
chk "no Postfix configuration: nothing to create" "$(printf '%s\n' "$out" | grep -c "Postfix's queue")" "0"


echo "=== PHP-FPM's status listener (specs/slow_request_diagnosis_words.md WP3) ==="
PF="$T/fpmstatus"
php_here "$PF" 7.4 8.1 8.3
mkdir -p "$PF/etc/apache2/conf-enabled" "$PF/etc/php/8.3/fpm/pool.d" "$PF/etc/php/8.1/fpm/pool.d" "$PF/etc/php/7.4/fpm/pool.d"
touch "$PF/etc/apache2/conf-enabled/php8.3-fpm.conf"
printf 'stale\n' > "$PF/etc/php/8.1/fpm/pool.d/zz-joinery-status.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PF" bash "$SCRIPT" 2>&1)"
chk "written for the version Apache hands PHP to" "$(grep -c '^pm.status_listen = /run/php/joinery-fpm-status.sock$' "$PF/etc/php/8.3/fpm/pool.d/zz-joinery-status.conf" 2>/dev/null)" "1"
chk "with the status path and a graceful reload's 10 s" "$(grep -cE '^(pm.status_path = /fpm-status|process_control_timeout = 10s|\[global\]|\[www\])$' "$PF/etc/php/8.3/fpm/pool.d/zz-joinery-status.conf")" "4"
chk "and no core files from a crashing worker" "$(grep -c '^rlimit_core = 0$' "$PF/etc/php/8.3/fpm/pool.d/zz-joinery-status.conf")" "1"
chk "removed from a version Apache does not use: two cannot hold one socket" "$(test -e "$PF/etc/php/8.1/fpm/pool.d/zz-joinery-status.conf" && echo kept || echo removed)" "removed"
chk "a PHP before 8.0 never gets one (no pm.status_listen)" "$(test -e "$PF/etc/php/7.4/fpm/pool.d/zz-joinery-status.conf" && echo written || echo none)" "none"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PF" bash "$SCRIPT" 2>&1)"
chk "a second run writes nothing" "$(printf '%s\n' "$out" | grep -c 'zz-joinery-status.conf')" "0"
rm -f "$PF/etc/apache2/conf-enabled/php8.3-fpm.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$PF" bash "$SCRIPT" 2>&1)"
chk "no PHP handed to by Apache: none kept anywhere" "$(ls "$PF"/etc/php/*/fpm/pool.d/zz-joinery-status.conf 2>/dev/null | wc -l)" "0"

echo "=== The settings folder a removed PHP left behind ==="
# 2026-12-21, dev: PHP 8.3 went with the OS upgrade, an owner's backup file
# kept /etc/php/8.3 there, and every run tuned, fenced and named that PHP.
GO="$T/phpgone"; php_here "$GO" 8.5; GS="$T/phpgonesite"
mkdir -p "$GO/etc/apache2/conf-enabled" "$GO/usr/lib/systemd/system" "$GO/etc/joinery" "$GO/var/www/html/alpha/public_html" "$GS/public_html" \
    "$GO/etc/php/8.3/fpm/pool.d" "$GO/etc/php/8.3/fpm/conf.d" "$GO/etc/php/8.3/apache2" "$GO/etc/php/8.2/fpm/pool.d" "$GO/etc/php/8.2/fpm/conf.d" \
    "$GO/etc/php/8.5/fpm/pool.d" "$GO/etc/php/8.5/fpm/conf.d" "$GO/etc/systemd/system/php8.3-fpm.service.d"
printf '0.8.800\n' > "$GS/public_html/VERSION"
printf '[Service]\nExecStart=/usr/sbin/php-fpm8.5\n' > "$GO/usr/lib/systemd/system/php8.5-fpm.service"
printf 'memory_limit = 999M\n' > "$GO/etc/php/8.5/fpm/php.ini"
: > "$GO/etc/php/8.3/fpm/pool.d/www.conf.bak"; : > "$GO/etc/php/8.3/apache2/php.ini.backup"
for v in 8.2 8.3 8.5; do for f in pool.d/zz-joinery-memory.conf pool.d/zz-joinery-sandbox.conf conf.d/99-joinery-sandbox.ini; do echo ours > "$GO/etc/php/$v/fpm/$f"; done; done
echo ours > "$GO/etc/systemd/system/php8.3-fpm.service.d/joinery-sandbox.conf"
gone() { JOINERY_HOUSEKEEPING_ROOT="$GO" JOINERY_HOUSEKEEPING_SANDBOX='sudo=none jail=answers proof=ok' bash "$SCRIPT" ignored "$GS" 2>&1; }
out="$(gone)"
chk "our files go from it and the owner's stay" "$(cd "$GO/etc/php/8.3" && find . -type f | sort | tr '\n' ' ')" "./apache2/php.ini.backup ./fpm/pool.d/www.conf.bak "
chk "a folder that held only ours goes whole" "$([ -e "$GO/etc/php/8.2" ] && echo kept || echo gone)" "gone"
chk "said once for each version" "$(grep -c 'settings file(s) of ours for PHP 8\.[23]: that PHP version is no longer here' <<<"$out")" "2"
chk "its fence settings go too, and the PHP that is here is fenced" "$([ -e "$GO/etc/systemd/system/php8.3-fpm.service.d" ] && echo kept || echo gone)/$([ -f "$GO/etc/systemd/system/php8.5-fpm.service.d/joinery-sandbox.conf" ] && echo fenced)" "gone/fenced"
chk "the PHP that is here keeps its settings" "$(ls "$GO/etc/php/8.5/fpm/pool.d/zz-joinery-sandbox.conf" "$GO/etc/php/8.5/fpm/conf.d/99-joinery-sandbox.ini" 2>/dev/null | wc -l)" "2"
out="$(gone)"
chk "the next run writes nothing there and never names it" "$(cd "$GO/etc/php/8.3" && find . -type f | wc -l)/$(grep -c '8\.3' <<<"$out")" "2/0"

echo "=== PHP's workers and PostgreSQL's memory follow the machine (specs/php_fpm_sizing_bare_metal.md WP4) ==="
MT="$T/metal"
php_here "$MT" 8.3
mkdir -p "$MT/proc" "$MT/usr/bin" "$MT/etc/php/8.3/fpm/pool.d" "$MT/etc/postgresql/16/main/conf.d"
printf 'MemTotal:        2057216 kB\n' > "$MT/proc/meminfo"    # 2009 MB, one CPU: jeremytunnell.com
touch "$MT/usr/bin/rspamd"
printf '[www]\npm.max_children = 5\n' > "$MT/etc/php/8.3/fpm/pool.d/www.conf"
printf "include_dir = 'conf.d'\n" > "$MT/etc/postgresql/16/main/postgresql.conf"
out="$(MEMORY_PLAN_CPUS=1 JOINERY_HOUSEKEEPING_ROOT="$MT" bash "$SCRIPT" 2>&1)"
chk "PHP gets 8 workers: 1,497 MB after the reserve, 8 a CPU" "$(grep -c '^pm.max_children = 8$' "$MT/etc/php/8.3/fpm/pool.d/zz-joinery-memory.conf" 2>/dev/null)" "1"
chk "PostgreSQL's share is of what the site has, not the whole machine" "$(grep -c '^shared_buffers = 299MB$' "$MT/etc/postgresql/16/main/conf.d/20-joinery-memory.conf" 2>/dev/null)" "1"
chk "the run says what it sized, and that PostgreSQL's change waits for a restart" \
    "$(printf '%s\n' "$out" | grep -c "PHP's workers: RAM available: 1497 MB")/$(printf '%s\n' "$out" | grep -c 'pending until the next PostgreSQL restart')" "1/1"
chk "no max_connections on a machine that is its own site: the packaged 100 holds 80 + 20" "$(grep -c max_connections "$MT/etc/postgresql/16/main/conf.d/20-joinery-memory.conf")" "0"
out="$(MEMORY_PLAN_CPUS=1 JOINERY_HOUSEKEEPING_ROOT="$MT" bash "$SCRIPT" 2>&1)"
# A section's timing line names its section and says nothing about it.
chk "a second run says nothing about either" "$(printf '%s\n' "$out" | grep -v -E '^housekeeping: .* took [0-9]+\.[0-9]s$' | grep -c -E "PHP's workers|PostgreSQL's memory")" "0"
chk "each section is followed by a line saying how long it took" "$(printf '%s\n' "$out" | grep -c -E '^housekeeping: 4b\. .* took [0-9]+\.[0-9]s$')" "1"
HK="$SITE_ROOT/maintenance_scripts/install_tools/host_housekeeping.sh"
calls="$(grep -F 'bash "${TUNERS_DIR}/tune_postgres_memory.sh"' "$HK")"
chk "the converger never restarts PostgreSQL to size it: every call takes pg_mode, and pg_mode is only --reload or --no-restart" \
    "$(printf '%s\n' "$calls" | grep -c .)/$(printf '%s\n' "$calls" | grep -c -F '"${pg_mode[@]}"')/$(grep -o 'pg_mode=([^)]*)' "$HK" | grep -c -v -x -E 'pg_mode=\((--reload|--no-restart)\)')" "1/1/0"
MC="$T/metal-ctr"; cp -r "$MT" "$MC"; rm -f "$MC"/etc/php/8.3/fpm/pool.d/zz-joinery-memory.conf "$MC"/etc/postgresql/16/main/conf.d/20-joinery-memory.conf; touch "$MC/.dockerenv"
MEMORY_PLAN_CPUS=1 JOINERY_HOUSEKEEPING_ROOT="$MC" bash "$SCRIPT" >/dev/null 2>&1
chk "a container is left to its own start (_site_start.sh)" "$(ls "$MC"/etc/php/8.3/fpm/pool.d/zz-joinery-memory.conf "$MC"/etc/postgresql/16/main/conf.d/20-joinery-memory.conf 2>/dev/null | wc -l)" "0"

echo "== the hourly security check on a developer's box: installed, a refusal said, not failed (localdev 2026-10-29) =="
# The decision alone, with its two helpers stubbed: the branch that uses it
# runs only against the real system.
DT="$(mktemp -d)"
mkdir -p "$DT/install_tools" "$DT/sysadmin_tools" "$DT/site/config"
cat > "$DT/install_tools/_tree_trust.sh" <<'STUB'
joinery_tree_owner_record() { echo "${STUB_OWNER}"; [ "${STUB_OWNER}" != root ]; }
STUB
cat > "$DT/install_tools/_host_restrictions.sh" <<'STUB'
host_restriction_on() { [ "${STUB_UNSIGNED:-0}" = 1 ]; }
STUB
dev_tree() {
    ( SCRIPT_DIR="$DT/install_tools"; SITE_ROOT="$DT/site"; SCK="$DT/sysadmin_tools/security_check.sh"; MACHINE="${STUB_MACHINE:-0}"
      eval "$(sed -n '/^sck_developer_tree() {/,/^}/p' "$HK")"
      sck_developer_tree && echo developer || echo node )
}
ME="$(id -un)"
chk "a record naming the account that owns the tree is a developer's box" "$(STUB_OWNER="$ME" dev_tree)" "developer"
chk "a record naming root is a node, and still fails" "$(STUB_OWNER=root dev_tree)" "node"
chk "a tree that drifted from its record is not the developer's" "$(STUB_OWNER=nobody dev_tree)" "node"
chk "a host that refuses unsigned code never is, whatever the record says" "$(STUB_OWNER="$ME" STUB_UNSIGNED=1 dev_tree)" "node"
# A machine reads nothing: the stub that would answer on is never reached.
cat > "$DT/install_tools/_host_restrictions.sh" <<'STUB'
host_restriction_on() { echo "restrictions read" >&2; return 1; }
STUB
chk "a machine run from the bundle is never a developer's box, and reads nothing" \
    "$(STUB_OWNER="$ME" STUB_MACHINE=1 dev_tree 2>&1)" "node"
cat > "$DT/install_tools/_host_restrictions.sh" <<'STUB'
host_restriction_on() { [ "${STUB_UNSIGNED:-0}" = 1 ]; }
STUB
touch "$DT/site/config/agent_signing_key"
chk "the publishing box is one by its signing key, whatever its record says" "$(STUB_OWNER=root dev_tree)" "developer"
rm -rf "$DT"
# The developer's box installs the check too (security_check.sh 1.4 trusts the
# recorded owner); its refusal there is said, never counted.
DEVBR="$(sed -n '/&& sck_developer_tree; then/,/^elif/p' "$HK")"
chk "a developer's box installs the hourly check, and a refusal there is said, not failed" \
    "$(grep -c 'bash "${SCK}" install' <<< "$DEVBR")|$(grep -c 'FAILED=1' <<< "$DEVBR")|$(grep -c 'not installed on this developer' <<< "$DEVBR")" "1|0|1"

echo "== A logrotate file an OS upgrade left obsolete =="
if command -v dpkg-query >/dev/null 2>&1; then
    RL="$T/fs_logrotate"; mkdir -p "$RL/etc/logrotate.d" "$RL/var/lib/dpkg"
    printf '/var/log/cloud-init.log {\n  rotate 6\n}\n' > "$RL/etc/logrotate.d/cloud-init"
    cp "$RL/etc/logrotate.d/cloud-init" "$RL/etc/logrotate.d/cloud-init-base"
    printf '/var/log/old.log {\n  rotate 2\n}\n' > "$RL/etc/logrotate.d/oldpkg"
    shipped="$(md5sum < "$RL/etc/logrotate.d/cloud-init" | cut -c1-32)"
    echo "# mine" >> "$RL/etc/logrotate.d/oldpkg"
    cat > "$RL/var/lib/dpkg/status" <<EOF
Package: cloud-init
Status: install ok installed
Version: 26.1
Architecture: all
Conffiles:
 /etc/logrotate.d/cloud-init $shipped obsolete

Package: cloud-init-base
Status: install ok installed
Version: 26.1
Architecture: all
Conffiles:
 /etc/logrotate.d/cloud-init-base $shipped

Package: oldpkg
Status: install ok installed
Version: 1.0
Architecture: all
Conffiles:
 /etc/logrotate.d/oldpkg $shipped obsolete
EOF
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RL" bash "$SCRIPT" 2>&1)"
    chk "the unedited obsolete file is removed, and said" \
        "$([ -e "$RL/etc/logrotate.d/cloud-init" ] && echo present || echo gone)/$(grep -c 'removed /etc/logrotate.d/cloud-init:' <<<"$out")" "gone/1"
    chk "the file its package ships now stays" "$([ -f "$RL/etc/logrotate.d/cloud-init-base" ] && echo kept)" "kept"
    chk "an obsolete file someone edited stays, and is named" \
        "$(grep -c '# mine' "$RL/etc/logrotate.d/oldpkg")/$(grep -c 'oldpkg is an obsolete logrotate file someone edited' <<<"$out")" "1/1"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RL" bash "$SCRIPT" 2>&1)"
    chk "a second run removes nothing" "$(grep -c 'removed /etc/logrotate.d/' <<<"$out")" "0"

    echo "== A server named localhost takes its site's name (section 4c, jeremytunnell-vps) =="
    RH="$T/fs_hostname"; mkdir -p "$RH/etc/cloud/cloud.cfg.d"
    printf 'localhost\n' > "$RH/etc/hostname"
    printf '127.0.0.1\tlocalhost\n::1\tlocalhost ip6-localhost\n' > "$RH/etc/hosts"
    domain="$(php "$SITE_ROOT/maintenance_scripts/install_tools/_config_value.php" "$SITE_ROOT/config/Globalvars_site.php" webDir | tr 'A-Z' 'a-z')"
    domain="${domain%%/*}"; domain="${domain%%:*}"; want="${domain//./-}"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
    chk "the machine takes its site's domain as one label, never the domain itself" "$(cat "$RH/etc/hostname")" "$want"
    chk "  resolvable as 127.0.1.1, the loopback lines kept" "$(grep -c "^127\.0\.1\.1[[:space:]]${want}$" "$RH/etc/hosts")|$(grep -c "^127\.0\.0\.1[[:space:]]localhost$" "$RH/etc/hosts")" "1|1"
    chk "  cloud-init keeps it" "$(grep -c '^preserve_hostname: true$' "$RH/etc/cloud/cloud.cfg.d/90-joinery-hostname.cfg")" "1"
    chk "  and says so" "$(grep -c "named this machine ${want}" <<<"$out")" "1"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
    chk "a second run changes nothing" "$(grep -c 'named this machine' <<<"$out")|$(grep -c '^127.0.1.1' "$RH/etc/hosts")" "0|1"
    # 1.51 named the machine with the bare domain: its own resolver then hid the domain's MX, TXT and NS.
    printf '%s\n' "$domain" > "$RH/etc/hostname"
    printf '127.0.0.1\tlocalhost\n127.0.1.1\t%s\n' "$domain" > "$RH/etc/hosts"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
    chk "a machine named with the bare domain is renamed to the one label" "$(cat "$RH/etc/hostname")|$(grep -c 'the site.s domain itself' <<<"$out")" "$want|1"
    chk "  its hosts line follows, the domain's line gone" "$(grep -c "^127\.0\.1\.1[[:space:]]${want}$" "$RH/etc/hosts")|$(grep -cF "$domain" "$RH/etc/hosts")" "1|0"
    printf 'web1\n' > "$RH/etc/hostname"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
    chk "a name someone gave the machine is never changed" "$(cat "$RH/etc/hostname")|$(grep -c 'named this machine' <<<"$out")" "web1|0"

    echo "== A Hetzner server's network settings are taken once (section 4d, B46) =="
    RN="$T/fs_netonce"; NETF="etc/cloud/cloud.cfg.d/91-joinery-network-once.cfg"
    mkdir -p "$RN/etc/cloud/cloud.cfg.d" "$RN/var/lib/cloud/instance"
    printf 'DataSourceHetzner: DataSourceHetzner\n' > "$RN/var/lib/cloud/instance/datasource"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" 2>&1)"
    chk "cloud-init asks for them only on a new server, and it is said" \
        "$(grep -v '^#' "$RN/$NETF" 2>/dev/null | tr -d ' \n')|$(grep -c 'network settings once' <<<"$out")" "updates:network:when:[boot-new-instance]|1"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" 2>&1)"
    chk "a second run changes nothing" "$(grep -c 'network settings once' <<<"$out")" "0"
    rm -f "$RN/var/lib/cloud/instance/datasource"
    JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" >/dev/null 2>&1
    chk "no source on record (cloud-init clean) leaves the file" "$([ -e "$RN/$NETF" ] && echo kept || echo gone)" "kept"
    printf 'DataSourceAkamai: DataSourceAkamai\n' > "$RN/var/lib/cloud/instance/datasource"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" 2>&1)"
    chk "the disk carried to another provider loses the file, and it is said" \
        "$([ -e "$RN/$NETF" ] && echo written || echo none)|$(grep -c 'is not Hetzner' <<<"$out")" "none|1"
    JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" >/dev/null 2>&1
    chk "another provider's server is left as it is" "$([ -e "$RN/$NETF" ] && echo written || echo none)" "none"
    printf 'updates:\n  network:\n    when: [boot-new-instance]\n' > "$RN/$NETF"
    JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" >/dev/null 2>&1
    chk "a file of the same name someone else wrote is kept" "$([ -e "$RN/$NETF" ] && echo kept || echo gone)" "kept"
    rm -f "$RN/$NETF"
    printf 'DataSourceHetzner: DataSourceHetzner\n' > "$RN/var/lib/cloud/instance/datasource"; : > "$RN/.dockerenv"
    JOINERY_HOUSEKEEPING_ROOT="$RN" bash "$SCRIPT" >/dev/null 2>&1
    chk "a container is left as it is" "$([ -e "$RN/$NETF" ] && echo written || echo none)" "none"

    echo "== An init script an OS upgrade left obsolete (grub-common, jeremytunnell-vps 2026-11-27) =="
    RI="$T/fs_initd"; mkdir -p "$RI/etc/init.d" "$RI/etc/rc2.d" "$RI/etc/rcS.d" "$RI/var/lib/dpkg"
    printf '#!/bin/sh\n# record successful boot\n' > "$RI/etc/init.d/grub-common"
    ln -s ../init.d/grub-common "$RI/etc/rc2.d/S01grub-common"
    ln -s ../init.d/grub-common "$RI/etc/rcS.d/S01grub-common"
    gsum="$(md5sum < "$RI/etc/init.d/grub-common" | cut -c1-32)"
    printf '#!/bin/sh\n# record successful boot\n# mine\n' > "$RI/etc/init.d/oldsvc"
    printf '#!/bin/sh\n' > "$RI/etc/init.d/cron"
    csum="$(md5sum < "$RI/etc/init.d/cron" | cut -c1-32)"
    {
        printf 'Package: grub-common\nStatus: install ok installed\nVersion: 2.14-2ubuntu2.1\nArchitecture: amd64\nConffiles:\n'
        printf ' /etc/init.d/grub-common %s obsolete\n /etc/init.d/oldsvc %s obsolete\n\n' "$gsum" "$gsum"
        printf 'Package: cron\nStatus: install ok installed\nVersion: 3.0\nArchitecture: amd64\nConffiles:\n'
        printf ' /etc/init.d/cron %s\n' "$csum"
    } > "$RI/var/lib/dpkg/status"
    out="$(JOINERY_HOUSEKEEPING_ROOT="$RI" bash "$SCRIPT" 2>&1)"
    chk "the unedited obsolete init script goes, with its rc.d links, and is said" \
        "$([ -e "$RI/etc/init.d/grub-common" ] && echo present || echo gone)/$(ls "$RI/etc/rc2.d" "$RI/etc/rcS.d" | grep -c grub)/$(grep -c 'removed /etc/init.d/grub-common and its rc.d links' <<<"$out")" "gone/0/1"
    chk "an init script its package still ships stays" "$([ -f "$RI/etc/init.d/cron" ] && echo kept)" "kept"
    chk "an obsolete one someone edited stays, and is named" \
        "$([ -f "$RI/etc/init.d/oldsvc" ] && echo kept)/$(grep -c 'oldsvc is an obsolete init script someone edited' <<<"$out")" "kept/1"
else
    echo "  SKIP: no dpkg-query on this machine"
fi

echo "=== The PHP service's fence (specs/php_service_sandbox.md D1, D8, D11) ==="
RS="$T/sbx"; SS="$T/sbxsite"
php_here "$RS" 8.5
mkdir -p "$RS/etc/php/8.5/fpm/pool.d" "$RS/etc/php/8.5/fpm/conf.d" "$RS/etc/sudoers.d" "$RS/etc/joinery" "$RS/usr/lib/systemd/system" \
    "$RS/var/www/html/alpha/public_html" "$RS/var/www/html/alpha/config/backup-ledger" "$RS/var/www/html/beta/public_html" "$RS/var/www/html/bad name/public_html" "$SS/public_html"
printf '0.8.800\n' > "$SS/public_html/VERSION"
printf '[Service]\nExecStart=/usr/sbin/php-fpm8.5\nExecStartPost=-/usr/lib/php/php-fpm-socket-helper install /run/php/php-fpm.sock\nExecStopPost=-/usr/lib/php/php-fpm-socket-helper remove /run/php/php-fpm.sock\n' > "$RS/usr/lib/systemd/system/php8.5-fpm.service"
for f in joinery-relay joinery-dkim-add joinery-mail-gateway joinery-office-editor someone-elses; do echo rule > "$RS/etc/sudoers.d/$f"; done
SD="$RS/etc/systemd/system/php8.5-fpm.service.d/joinery-sandbox.conf"
sbx() { JOINERY_HOUSEKEEPING_ROOT="$RS" JOINERY_HOUSEKEEPING_SANDBOX="$1" bash "$SCRIPT" ignored "$SS" 2>&1; }
out="$(JOINERY_HOUSEKEEPING_ROOT="$RS" bash "$SCRIPT" ignored "$SS" 2>&1)"
chk "a fixture that does not ask for the section gets no fence" "$([ -e "$SD" ] && echo written || echo none)" "none"
out="$(sbx 'sudo=rules jail=answers proof=ok')"
chk "sudo still gives the web user something: no fence, and it says which condition" "$([ -e "$SD" ] && echo written || echo none)/$(grep -c 'no PHP fence: sudo still lets the web user run something' <<<"$out")" "none/1"
chk "the four rule files the plugins once wrote are removed by name first, and no other" "$(ls "$RS/etc/sudoers.d" | tr '\n' ' ')" "someone-elses "
out="$(sbx 'sudo=none jail=silent proof=ok')"
chk "the jail's daemon does not answer: no fence" "$([ -e "$SD" ] && echo written || echo none)/$(grep -c "no PHP fence: the jail launcher daemon does not answer" <<<"$out")" "none/1"
touch "$RS/etc/joinery/php-sandbox.off"; out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a machine that opted out is left alone, quietly" "$([ -e "$SD" ] && echo written || echo none)/$(grep -v ' took ' <<<"$out" | grep -ci 'fence')" "none/0"
rm -f "$RS/etc/joinery/php-sandbox.off"
# Whose code tree the machine holds is no reason to leave it unfenced: the same
# script beside a stub that says this site's tree is a developer's account's.
DV="$T/dev_scripts"; mkdir -p "$DV/install_tools" "$DV/sysadmin_tools"
ln -s "$(dirname "$SCRIPT")"/* "$DV/install_tools/"; ln -s "$(dirname "$SCRIPT")"/../sysadmin_tools/* "$DV/sysadmin_tools/"
rm -f "$DV/install_tools/_tree_trust.sh"
printf 'joinery_tree_owner_record() { echo "%s"; }\n' "$(id -un)" > "$DV/install_tools/_tree_trust.sh"
chk "the stub makes this machine a developer's by its record" "$( SCRIPT_DIR="$DV/install_tools"; SITE_ROOT="$SS"; SCK="$DV/sysadmin_tools/security_check.sh"; MACHINE=0; FS_ROOT="$RS"
    eval "$(sed -n '/^sck_developer_tree() {/,/^}/p' "$SCRIPT")"; sck_developer_tree && echo developer || echo node )" "developer"
dsbx() { JOINERY_HOUSEKEEPING_ROOT="$RS" JOINERY_HOUSEKEEPING_SANDBOX="$1" bash "$DV/install_tools/$(basename "$SCRIPT")" ignored "$SS" 2>&1; }
dsbx 'sudo=none jail=answers proof=ok' >/dev/null
chk "and it is fenced like any other" "$([ -e "$SD" ] && echo written || echo none)" "written"
touch "$RS/etc/joinery/php-sandbox.off"; dsbx 'sudo=none jail=answers proof=ok' >/dev/null; rm -f "$RS/etc/joinery/php-sandbox.off"
chk "until it opts out" "$([ -e "$SD" ] && echo written || echo none)" "none"
# An exemption that answers from the fixture in a test run passes the lines above, so none may be in the script.
chk "no fence asks the fixture whose machine this is, and no .on file is read" "$(grep -cE 'sbx_fixture box|(php|postgresql)-sandbox\.on\b' "$SCRIPT")" "0"
out="$(sbx 'sudo=none jail=answers proof=ok')"; rc=$?
chk "both conditions hold: the fence is written, proven and said" "$rc/$([ -f "$SD" ] && echo written)/$(grep -c 'PHP runs inside its fence' <<<"$out")" "0/written/1"
chk "it names the web user, no new privileges and a read-only disk" "$(grep -cxE 'User=www-data|Group=www-data|NoNewPrivileges=yes|ProtectSystem=strict|MemoryDenyWriteExecute=yes' "$SD")" "5"
chk "the packaged socket-helper lines keep root, after an emptying line each" "$(grep -c '^ExecStartPost=$' "$SD")$(grep -c '^ExecStartPost=+-/usr/lib/php/php-fpm-socket-helper install' "$SD")$(grep -c '^ExecStopPost=$' "$SD")$(grep -c '^ExecStopPost=+-/usr/lib/php/php-fpm-socket-helper remove' "$SD")" "1111"
chk "each site's six folders are writable, the backup ledger of the one site that has it, and PHP's own four" "$(grep -c '^ReadWritePaths=-/var/www/html/alpha/' "$SD")/$(grep -c '^ReadWritePaths=-/var/www/html/beta/' "$SD")/$(grep -cxE 'ReadWritePaths=-(/var/lib/php|/run/php|/var/lib/joinery/sites|/var/log/joinery-php)' "$SD")/$(grep -c '^ReadWritePaths=' "$SD")/$(grep -cxE 'ReadWritePaths=-/var/www/html/(alpha|beta)/config/backup-ledger' "$SD")" "7/6/4/17/1"
chk "nothing runs from a folder PHP can write, nor from the temp folders" "$(grep -c '^NoExecPaths=' "$SD")/$(grep -cxE 'NoExecPaths=-(/tmp|/var/tmp|/dev/shm)' "$SD")" "20/3"
chk "a folder whose name could not sit in a settings file is not a site" "$(grep -c 'bad name' "$SD" "$RS/etc/joinery/jail-roots" | tr '\n' ' ')" "$SD:0 $RS/etc/joinery/jail-roots:0 "
chk "the metadata addresses are refused, both families" "$(grep -c '^IPAddressDeny=169.254.0.0/16 fe80::/10 ' "$SD")" "1"
mkdir -p "$RS/etc/systemd/system/php7.4-fpm.service.d"; : > "$RS/etc/systemd/system/php7.4-fpm.service.d/joinery-sandbox.conf"; : > "$RS/etc/systemd/system/php7.4-fpm.service.d/someone-elses.conf"
mkdir -p "$RS/etc/systemd/system/php7.3-fpm.service.d"; : > "$RS/etc/systemd/system/php7.3-fpm.service.d/joinery-sandbox.conf"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "the fence settings of a PHP version no longer here are removed, said once each, and another's file in the folder stays" "$(grep -c 'removed the fence settings of php7\.[34]-fpm' <<<"$out")/$(ls "$RS/etc/systemd/system/php7.4-fpm.service.d" | tr '\n' ' ')/$([ -e "$RS/etc/systemd/system/php7.3-fpm.service.d" ] && echo kept || echo gone)/$([ -f "$SD" ] && echo fenced)" "2/someone-elses.conf /gone/fenced"
rm -rf "${RS:?}/etc/systemd/system/php7.4-fpm.service.d"
chk "the jail's list names the same sites, and /usr" "$(tr '\n' ' ' < "$RS/etc/joinery/jail-roots")" "/var/www/html/alpha /var/www/html/beta /usr "
chk "PHP's log moves where the web user can write, and a page's command-line PHP reads one more settings folder" "$(grep -cxE 'error_log = /var/log/joinery-php/php8.5-fpm.log|env\[PHP_INI_SCAN_DIR\] = ":/etc/joinery/php-web-cli.d"' "$RS/etc/php/8.5/fpm/pool.d/zz-joinery-sandbox.conf")" "2"
chk "the regex compiler is off for the pool and for that command-line PHP" "$(grep -c '^pcre.jit = 0$' "$RS/etc/php/8.5/fpm/conf.d/99-joinery-sandbox.ini")$(grep -c '^pcre.jit=0$' "$RS/etc/joinery/php-web-cli.d/joinery-sandbox.ini")" "11"
chk "the log is rotated as the web user" "$(grep -c 'su www-data adm' "$RS/etc/logrotate.d/joinery-php")" "1"
before="$(tree_sum "$RS")"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a second run changes no file and restarts nothing" "$([ "$(tree_sum "$RS")" == "$before" ] && echo same)/$(grep -c 'would be restarted' <<<"$out")" "same/0"
out="$(sbx 'sudo=rules jail=answers proof=ok')"
chk "a fenced server stays fenced when a condition stops holding, and warns" "$([ -f "$SD" ] && echo written)/$(grep -c 'WARNING - the PHP fence stays, though sudo' <<<"$out")" "written/1"
mkdir -p "$RS/var/www/html/beta/config/backup-ledger"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a ledger made later joins the list, which restarts the service with it writable (review F2)" "$(grep -cx 'ReadWritePaths=-/var/www/html/beta/config/backup-ledger' "$SD")/$(grep -c 'would be restarted' <<<"$out")" "1/1"
rmdir "$RS/var/www/html/beta/config/backup-ledger"; ln -s /etc "$RS/var/www/html/beta/config/backup-ledger"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a link in the ledger's place is not listed" "$(grep -c 'beta/config/backup-ledger' "$SD")" "0"
rm -f "$RS/var/www/html/beta/config/backup-ledger"
mkdir -p "$RS/var/www/html/gamma/public_html"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a new site joins both lists and the service is restarted" "$(grep -c '^ReadWritePaths=-/var/www/html/gamma/' "$SD")/$(grep -c '^/var/www/html/gamma$' "$RS/etc/joinery/jail-roots")/$(grep -c 'would be restarted' <<<"$out")" "6/1/1"
touch "$RS/etc/joinery/php-sandbox.off"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "the off switch removes the fence and its PHP settings" "$([ -e "$SD" ] && echo written || echo none)/$(ls "$RS/etc/php/8.5/fpm/pool.d" "$RS/etc/php/8.5/fpm/conf.d" | grep -c joinery-sandbox)/$(grep -c 'the PHP fence was removed: /etc/joinery/php-sandbox.off is there' <<<"$out")" "none/0/1"
rm -f "$RS/etc/joinery/php-sandbox.off"
out="$(sbx 'sudo=none jail=answers proof=failed')"; rc=$?
chk "a failed proof takes the fence back, fails the run and leaves the mark" "$rc/$([ -e "$SD" ] && echo written || echo none)/$(head -n 1 "$RS/var/lib/joinery/php-sandbox.failed" 2>/dev/null)/$(grep -c 'the PHP fence was taken back' <<<"$out")" "1/none/0.8.800/1"
out="$(sbx 'sudo=none jail=answers proof=ok')"; rc=$?
chk "the next run on that release writes no fence, and does not fail" "$rc/$([ -e "$SD" ] && echo written || echo none)/$(grep -c 'no PHP fence: it failed its proof on this release' <<<"$out")" "0/none/1"
printf '0.8.801\n' > "$SS/public_html/VERSION"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a newer release clears the mark and fences" "$([ -f "$SD" ] && echo written)/$([ -e "$RS/var/lib/joinery/php-sandbox.failed" ] && echo mark || echo cleared)" "written/cleared"
mkdir -p "$RS/var/www/html/delta/public_html"
out="$(sbx 'sudo=none jail=answers proof=ok silent=delta')"; rc=$?
chk "a site that does not answer even before the change is named and not asked: the fence stays (review F1)" "$rc/$([ -f "$SD" ] && echo written)/$(grep -c 'the site delta does not answer its proof page as it is' <<<"$out")/$(grep -c '^ReadWritePaths=-/var/www/html/delta/' "$SD")" "0/written/1/6"
SL="$RS/var/lib/joinery/php-sandbox.silent"
chk "and its name is kept for later runs (review H2)" "$(cat "$SL" 2>/dev/null)" "delta"
out="$(sbx 'sudo=none jail=answers proof=ok later=silent')"; rc=$?
chk "a later run that changes nothing asks it again, with no restart; still silent, it stays listed and is said" "$rc/$(grep -c 'would be restarted' <<<"$out")/$(cat "$SL" 2>/dev/null)/$(grep -c 'the site delta still does not answer its proof page' <<<"$out")" "0/0/delta/1"
out="$(sbx 'sudo=none jail=answers proof=ok later=ok')"; rc=$?
chk "once it proves itself it leaves the list" "$rc/$([ -e "$SL" ] && echo listed || echo cleared)/$(grep -c 'the site delta, silent when the change was made, now proves' <<<"$out")/$([ -f "$SD" ] && echo written)" "0/cleared/1/written"
printf 'delta\n' > "$SL"
out="$(sbx 'sudo=none jail=answers proof=ok later=failed')"; rc=$?
chk "one that answers later and does not prove it takes the fence back, as any failed proof" "$rc/$([ -e "$SD" ] && echo written || echo none)/$([ -e "$SL" ] && echo listed || echo cleared)/$(sed -n '2p' "$RS/var/lib/joinery/php-sandbox.failed" | grep -c 'the site delta, silent when the change was made, answers now')" "1/none/cleared/1"
rm -f "$RS/var/lib/joinery/php-sandbox.failed"; sbx 'sudo=none jail=answers proof=ok' >/dev/null
chk "(the fence is back for the rows below)" "$([ -f "$SD" ] && echo written)" "written"
: > "$RS/var/lib/joinery/php-sandbox.proving"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a run that finds the proving file proves again and clears it (review F3)" "$(grep -c 'would be restarted' <<<"$out")/$([ -e "$RS/var/lib/joinery/php-sandbox.proving" ] && echo left || echo cleared)" "1/cleared"
printf 'unknown\nno version\n' > "$RS/var/lib/joinery/php-sandbox.failed"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a mark that names no version is older than any release (review F2)" "$([ -e "$RS/var/lib/joinery/php-sandbox.failed" ] && echo mark || echo cleared)" "cleared"
mkdir -p "$RS/var/lib/joinery/sites/alpha"; echo leftover > "$RS/var/lib/joinery/sites/alpha/php_sandbox_proof"
printf '0.8.900\nlater\n' > "$RS/var/lib/joinery/php-sandbox.failed"; touch "$RS/etc/joinery/php-sandbox.off"; sbx 'sudo=none jail=answers proof=ok' >/dev/null; rm -f "$RS/etc/joinery/php-sandbox.off"
out="$(sbx 'sudo=none jail=answers proof=ok')"
chk "a mark from a newer release than this tree's holds" "$([ -e "$SD" ] && echo written || echo none)" "none"
chk "taking the fence off removes a token a killed run left (review F4)" "$([ -e "$RS/var/lib/joinery/sites/alpha/php_sandbox_proof" ] && echo left || echo gone)" "gone"
chk "the reason kept for the host report has no apostrophe to lose" "$(cat "$RS/var/lib/joinery/php-sandbox.why" | tr -cd "'" | wc -c)" "0"

RH="$T/sbxold"
php_here "$RH" 8.5
mkdir -p "$RH/etc/php/8.5/fpm/pool.d" "$RH/etc/php/8.5/fpm/conf.d" "$RH/etc/sudoers.d" "$RH/etc/joinery" "$RH/usr/lib/systemd/system" \
    "$RH/var/www/html/newer/public_html/includes" "$RH/var/www/html/newer/config" "$RH/var/www/html/older/public_html/includes" "$RH/var/www/html/older/config" \
    "$RH/var/www/html/notsetup/public_html"
printf '[Service]\nExecStart=/usr/sbin/php-fpm8.5\nExecStartPost=-/usr/lib/php/php-fpm-socket-helper install /run/php/php-fpm.sock\nExecStopPost=-/usr/lib/php/php-fpm-socket-helper remove /run/php/php-fpm.sock\n' > "$RH/usr/lib/systemd/system/php8.5-fpm.service"
touch "$RH/var/www/html/newer/config/Globalvars_site.php" "$RH/var/www/html/older/config/Globalvars_site.php" "$RH/var/www/html/newer/public_html/includes/php_sandbox_proof_route.php"
HD="$RH/etc/systemd/system/php8.5-fpm.service.d/joinery-sandbox.conf"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" JOINERY_HOUSEKEEPING_SANDBOX='sudo=none jail=answers proof=ok' bash "$SCRIPT" ignored "$SS" 2>&1)"; rc=$?
chk "a site on a release from before the fence holds it off the whole server, and is named (review H1)" "$rc/$([ -e "$HD" ] && echo written || echo none)/$(cat "$RH/var/lib/joinery/php-sandbox.why" 2>/dev/null)" "0/none/the site older has no proof page (a release from before the fence, or a tree missing a file)"
touch "$RH/var/www/html/older/public_html/includes/php_sandbox_proof_route.php"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" JOINERY_HOUSEKEEPING_SANDBOX='sudo=none jail=answers proof=ok' bash "$SCRIPT" ignored "$SS" 2>&1)"
chk "once every set-up site has the proof page the fence is written; a folder with no config is not asked for one" "$([ -f "$HD" ] && echo written)/$([ -e "$RH/var/lib/joinery/php-sandbox.why" ] && echo why || echo none)" "written/none"
rm -f "$RH/var/www/html/older/public_html/includes/php_sandbox_proof_route.php"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" JOINERY_HOUSEKEEPING_SANDBOX='sudo=none jail=answers proof=ok' bash "$SCRIPT" ignored "$SS" 2>&1)"
chk "a fenced server stays fenced when such a site turns up, and warns" "$([ -f "$HD" ] && echo written)/$(grep -c 'the site older has no proof page (a release from before the fence, or a tree missing a file)' <<<"$out")" "written/1"

echo "=== PostgreSQL's fence (specs/php_service_sandbox.md D9) ==="
RP="$T/pgs"; SP="$T/pgssite"
mkdir -p "$RP/etc/postgresql/18/main/conf.d" "$RP/etc/postgresql/17/second" "$RP/etc/postgresql/18/bad name" "$RP/etc/joinery" \
    "$RP/var/lib/postgresql/18/main/pg_tblspc" "$RP/var/lib/postgresql/17/second" "$RP/mnt/fast/ts1/PG_18_202406281" "$RP/mnt/planted" "$SP/public_html"
printf '0.8.800\n' > "$SP/public_html/VERSION"
printf "data_directory = '/var/lib/postgresql/18/main'\t\t# where\nport = 5432\ninclude_dir = 'conf.d'\n" > "$RP/etc/postgresql/18/main/postgresql.conf"
printf "data_directory = '/var/lib/postgresql/17/second'\nport = 5433\ninclude_dir = 'conf.d'\n" > "$RP/etc/postgresql/17/second/postgresql.conf"
printf "data_directory = '/tmp'\n" > "$RP/etc/postgresql/18/bad name/postgresql.conf"
ln -s "$RP/mnt/fast/ts1" "$RP/var/lib/postgresql/18/main/pg_tblspc/16400"
ln -s "$RP/mnt/planted" "$RP/var/lib/postgresql/18/main/pg_tblspc/16401"
PU="$RP/etc/systemd/system"; PD="$PU/postgresql@18-main.service.d/joinery-sandbox.conf"; PD2="$PU/postgresql@17-second.service.d/joinery-sandbox.conf"
PJ="$RP/etc/postgresql/18/main/conf.d/joinery-jit.conf"; PL="$RP/var/lib/joinery"
pgs() { JOINERY_HOUSEKEEPING_ROOT="$RP" JOINERY_HOUSEKEEPING_SANDBOX="$1" bash "$SCRIPT" ignored "$SP" 2>&1; }
out="$(JOINERY_HOUSEKEEPING_ROOT="$RP" bash "$SCRIPT" ignored "$SP" 2>&1)"
chk "a fixture that does not ask for it writes nothing" "$(ls "$PU" 2>/dev/null | wc -l)" "0"
out="$(pgs 'pg=answers')"; rc=$?
chk "a settings file per cluster, never one for every cluster's unit (review R1)" "$rc/$([ -f "$PD" ] && echo main)/$([ -f "$PD2" ] && echo second)/$([ -e "$PU/postgresql@.service.d" ] && echo template || echo none)/$(ls "$PU" | wc -l)" "0/main/second/none/2"
chk "each cluster's own data folder, and a real tablespace's folder" \
    "$(grep -cxE 'ReadWritePaths=-/var/lib/postgresql/18/main|ReadWritePaths=-/mnt/fast/ts1|ReadWritePaths=-/run/postgresql|ReadWritePaths=-/var/log/postgresql' "$PD")/$(grep -c '^ReadWritePaths=' "$PD")/$(grep -cx 'ReadWritePaths=-/var/lib/postgresql/17/second' "$PD2")/$(grep -c '^ReadWritePaths=' "$PD2")" "4/4/1/3"
chk "a link in the data folder to a folder that is no tablespace widens nothing (review R5)" "$(grep -c 'planted' "$PD")" "0"
chk "the tried set, with no writable-and-executable memory" "$(grep -cxE 'NoNewPrivileges=yes|ProtectSystem=strict|PrivateTmp=yes|ProtectHome=yes|PrivateDevices=yes|MemoryDenyWriteExecute=yes|RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6' "$PD")" "7"
chk "the query compiler is off and unavailable, in each cluster" "$(grep -cxE "jit = off|jit_provider = 'joinery_none'" "$PJ")/$([ -f "$RP/etc/postgresql/17/second/conf.d/joinery-jit.conf" ] && echo written)" "2/written"
chk "a folder that is not a cluster's name gets nothing and holds nothing off" "$(ls "$RP/etc/postgresql/18/bad name" | wc -l)/$(ls "$PU" | wc -l)" "1/2"
chk "each running cluster is restarted once, it is said, and nothing is left to prove" "$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'PostgreSQL runs inside its fence: 2 cluster' <<<"$out")/$([ -e "$PL/postgresql-sandbox.proving" ] && echo left || echo cleared)" "2/1/cleared"
chk "the folder it could not name is said, for the host report (review R9)" "$(cat "$PL/postgresql-sandbox.why")" "cluster folder 18/bad_name has a name or settings file this section cannot read"
rm -rf "$RP/etc/postgresql/18/bad name"; pgs 'pg=answers' >/dev/null
chk "with it gone no reason is left" "$([ -e "$PL/postgresql-sandbox.why" ] && echo why || echo none)" "none"
before="$(tree_sum "$RP")"; out="$(pgs 'pg=answers')"
chk "a second run changes no file and restarts nothing" "$([ "$(tree_sum "$RP")" == "$before" ] && echo same)/$(grep -c 'would be restarted' <<<"$out")" "same/0"
mkdir -p "$RP/etc/postgresql/19/main" "$RP/var/lib/postgresql/19/main"
printf "data_directory = '/var/lib/postgresql/19/main'\nport = 5434\ninclude_dir = 'conf.d'\n" > "$RP/etc/postgresql/19/main/postgresql.conf"
chk "a cluster made after the run has no settings file applied to it (review R1)" "$(ls "$PU" | grep -c '19-main\|postgresql@\.service')" "0"
out="$(pgs 'pg=answers')"
chk "the next run gives it its own and proves it; the clusters that did not change are not restarted (review R6)" "$([ -f "$PU/postgresql@19-main.service.d/joinery-sandbox.conf" ] && echo written)/$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'postgresql@19-main would be restarted' <<<"$out")/$(grep -c 'PostgreSQL runs inside its fence: 1 cluster' <<<"$out")" "written/1/1/1"
rm -f "$RP/etc/postgresql/19/main/postgresql.conf"; out="$(pgs 'pg=answers')"
chk "a dropped cluster's settings file goes, and the compiler file pg_dropcluster leaves behind, with no restart" "$([ -e "$PU/postgresql@19-main.service.d" ] && echo left || echo gone)/$([ -e "$RP/etc/postgresql/19/main" ] && echo left || echo gone)/$(grep -c 'would be restarted' <<<"$out")" "gone/gone/0"
rm -rf "$RP/etc/postgresql/19"
mkdir -p "$PU/postgresql@.service.d"; echo old > "$PU/postgresql@.service.d/joinery-sandbox.conf"; echo keep > "$PU/postgresql@.service.d/joinery-data-root.conf"
out="$(pgs 'pg=answers')"
chk "a one-for-all file from an earlier build is removed, and another script's file beside it stays" "$([ -e "$PU/postgresql@.service.d/joinery-sandbox.conf" ] && echo left || echo gone)/$(cat "$PU/postgresql@.service.d/joinery-data-root.conf")/$(grep -c 'would be restarted' <<<"$out")" "gone/keep/2"
rm -rf "$PU/postgresql@.service.d"
touch "$RP/etc/joinery/postgresql-sandbox.off"; out="$(pgs 'pg=answers')"
chk "the off switch removes every settings file and compiler file, restarts, and leaves the reason" "$(ls "$PU" | wc -l)/$([ -e "$PJ" ] && echo written || echo none)/$(grep -c 'would be restarted' <<<"$out")/$(cat "$PL/postgresql-sandbox.why")" "0/none/2//etc/joinery/postgresql-sandbox.off is there"
rm -f "$RP/etc/joinery/postgresql-sandbox.off"
out="$(pgs 'pg=busy')"; rc=$?
chk "a backup or restore is running: nothing is written this run, and it is said (review S1)" "$rc/$(ls "$PU" | wc -l)/$(grep -c 'the PostgreSQL fence waits' <<<"$out")/$(cat "$PL/postgresql-sandbox.why")" "0/0/1/a change waits for a running backup or restore to finish"
out="$(pgs 'pg=stopped')"; rc=$?
chk "no cluster running: nothing is written, nothing is said to be proven, and why is kept (reviews R2, R8)" "$rc/$(ls "$PU" | wc -l)/$(grep -c 'answered' <<<"$out")/$([ -e "$PL/postgresql-sandbox.proving" ] && echo owed || echo none)/$(grep -c 'is not running; it is fenced when a run finds it running' "$PL/postgresql-sandbox.why")" "0/0/0/none/1"
out="$(pgs 'pg=answers pgdown=17-second')"
chk "one cluster stopped while the other runs: the running one is fenced and proven, the stopped one gets no file" "$([ -f "$PD" ] && echo main)/$([ -e "$PD2" ] && echo second || echo none)/$(grep -c 'would be restarted' <<<"$out")/$([ -e "$PL/postgresql-sandbox.proving" ] && echo owed || echo cleared)/$(grep -c 'cluster 17/second is not running' "$PL/postgresql-sandbox.why")" "main/none/1/cleared/1"
out="$(pgs 'pg=answers')"
chk "the run that finds it running fences and proves it, and restarts only it" "$([ -f "$PD2" ] && echo second)/$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'postgresql@17-second would be restarted' <<<"$out")/$([ -e "$PL/postgresql-sandbox.why" ] && echo why || echo none)" "second/1/1/none"
: > "$PL/postgresql-sandbox.proving"; out="$(pgs 'pg=answers')"
chk "a run that finds the proving file restarts and proves every running cluster" "$(grep -c 'would be restarted' <<<"$out")/$([ -e "$PL/postgresql-sandbox.proving" ] && echo owed || echo cleared)" "2/cleared"
touch "$RP/etc/joinery/postgresql-sandbox.off"; pgs 'pg=answers' >/dev/null; rm -f "$RP/etc/joinery/postgresql-sandbox.off"
JOINERY_HOUSEKEEPING_ROOT="$RP" JOINERY_HOUSEKEEPING_SANDBOX='pg=answers' bash "$DV/install_tools/$(basename "$SCRIPT")" ignored "$SP" >/dev/null 2>&1
chk "a machine whose code tree is a developer's by its record is fenced like any other" "$([ -e "$PD" ] && echo written || echo none)" "written"
touch "$RP/etc/joinery/postgresql-sandbox.off"; pgs 'pg=answers' >/dev/null; rm -f "$RP/etc/joinery/postgresql-sandbox.off"
out="$(pgs 'pg=silent')"; rc=$?
chk "a cluster that does not answer: taken back, the run fails, a mark and a reason are left" "$rc/$(ls "$PU" | wc -l)/$([ -e "$PJ" ] && echo written || echo none)/$(head -n 1 "$PL/postgresql-sandbox.failed" 2>/dev/null)/$([ -e "$PL/postgresql-sandbox.proving" ] && echo left || echo cleared)/$(grep -c 'it failed its proof on release 0.8.800' "$PL/postgresql-sandbox.why")" "1/0/none/0.8.800/cleared/1"
out="$(pgs 'pg=answers')"; rc=$?
chk "the next run on that release writes nothing and does not fail" "$rc/$(ls "$PU" | wc -l)/$(grep -c 'no PostgreSQL fence: it failed its proof on this release' <<<"$out")" "0/0/1"
printf '0.8.801\n' > "$SP/public_html/VERSION"; pgs 'pg=answers' >/dev/null
chk "a newer release clears the mark and fences" "$([ -f "$PD" ] && echo written)/$([ -e "$PL/postgresql-sandbox.failed" ] && echo mark || echo cleared)" "written/cleared"
rm -f "$PJ"; out="$(pgs 'pg=broken')"; rc=$?
chk "a cluster that starts neither with the fence nor without it: the fence is not blamed, no mark is left, the run fails and says so (review Q1)" "$rc/$([ -e "$PL/postgresql-sandbox.failed" ] && echo mark || echo none)/$(grep -c 'does not start, with the fence or without it' <<<"$out")/$(grep -c 'does not start, with the fence or without it' "$PL/postgresql-sandbox.why" 2>/dev/null)" "1/none/1/1"
out="$(pgs 'pg=answers')"; rc=$?
chk "and the next run that finds it running fences it again, on the same release" "$rc/$([ -f "$PD" ] && echo written)/$([ -f "$PJ" ] && echo compiler-off)" "0/written/compiler-off"
mkdir -p "$RP/etc/postgresql/18/gone/conf.d" "$T/pg-elsewhere/conf.d"; : > "$T/pg-elsewhere/conf.d/joinery-jit.conf"; ln -s "$T/pg-elsewhere" "$RP/etc/postgresql/18/linked"; : > "$RP/etc/postgresql/18/gone/conf.d/joinery-jit.conf"
pgs 'pg=answers' >/dev/null
chk "a dropped cluster's compiler file and empty folders go; one reached through a link in the version folder is left alone (review F8)" "$([ -e "$RP/etc/postgresql/18/gone" ] && echo left || echo gone)/$([ -e "$T/pg-elsewhere/conf.d/joinery-jit.conf" ] && echo kept || echo REMOVED)" "gone/kept"
rm -f "$RP/etc/postgresql/18/linked"
out="$(pgs 'pg=jiton')"; rc=$?
chk "nothing to restart: a compiler setting is not looked for, and nothing changes" "$rc/$([ -f "$PD" ] && echo written)" "0/written"
rm -f "$PJ"; out="$(pgs 'pg=jiton')"; rc=$?
chk "a fenced cluster that answers with its compiler turned on keeps its fence: warned, the run fails, no mark (review F3)" "$rc/$([ -f "$PD" ] && echo written)/$([ -e "$PL/postgresql-sandbox.failed" ] && echo mark || echo none)/$(grep -c 'jit is not off inside the fence' <<<"$out")" "1/written/none/1"
pgs 'pg=answers' >/dev/null
sed -i "s|^include_dir.*||" "$RP/etc/postgresql/17/second/postgresql.conf"; out="$(pgs 'pg=answers')"; rc=$?
chk "a cluster that reads no conf.d loses its fence alone: it is restarted and asked only to checkpoint, the other is not touched (review R6)" "$rc/$([ -e "$PD" ] && echo main)/$([ -e "$PD2" ] && echo second || echo none)/$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'postgresql@17-second would be restarted' <<<"$out")/$(grep -c 'cluster 17/second does not read a conf.d folder' "$PL/postgresql-sandbox.why")/$([ -e "$PL/postgresql-sandbox.failed" ] && echo mark || echo none)" "0/main/none/1/1/1/none"
rm -f "$PJ"; pgs 'pg=answers pgdown=18-main' >/dev/null
chk "a running cluster that cannot be fenced is the reason kept, not a stopped one listed after it" "$(cat "$PL/postgresql-sandbox.why")" "cluster 17/second does not read a conf.d folder, so its compiler cannot be turned off"
pgs 'pg=answers' >/dev/null
mkdir -p "$RP/etc/postgresql/19/main" "$RP/var/lib/postgresql/19/main"
printf "data_directory = '/var/lib/postgresql/19/main'\nport = 5434\ninclude_dir = 'conf.d'\n" > "$RP/etc/postgresql/19/main/postgresql.conf"
out="$(pgs 'pg=answers')"; rc=$?
chk "with an unfenceable cluster running beside it, a new cluster is still fenced and proven, and no fence is taken back (review R6)" "$rc/$([ -f "$PU/postgresql@19-main.service.d/joinery-sandbox.conf" ] && echo written)/$([ -e "$PD" ] && echo main)/$(grep -c 'would be restarted' <<<"$out")/$([ -e "$PL/postgresql-sandbox.failed" ] && echo mark || echo none)" "0/written/main/1/none"
rm -rf "$RP/etc/postgresql/19"; pgs 'pg=answers' >/dev/null
printf "port = 5433\ninclude_dir = 'conf.d'\n" > "$RP/etc/postgresql/17/second/postgresql.conf"; out="$(pgs 'pg=answers')"
chk "a data folder that cannot be read from the settings: that cluster gets no fence, and why" "$([ -e "$PD" ] && echo main)/$([ -e "$PD2" ] && echo second || echo none)/$(grep -c 'the data folder of cluster 17/second could not be read' "$PL/postgresql-sandbox.why")" "main/none/1"
chk "the stand-in proof reads the files: a fenced cluster with no compiler file does not answer" "$(grep -c 'kind}" == fenced && ! -f "${dir}/conf.d/${PGS_JIT_NAME}"' "$SCRIPT")" "1"

echo "=== Web PHP binds system libraries only at start-up (specs/php_service_sandbox.md D10) ==="
RF="$T/ffi"; SF="$T/ffisite"
php_here "$RF" 8.5
mkdir -p "$RF/etc/php/8.5/fpm/conf.d" "$RF/etc/joinery" "$RF/var/www/html/alpha/public_html/includes" "$RF/var/www/html/beta/public_html/includes" "$SF/public_html"
printf '0.8.800\n' > "$SF/public_html/VERSION"; printf '0.8.799\n' > "$RF/var/www/html/alpha/public_html/VERSION"; printf '0.8.800\n' > "$RF/var/www/html/beta/public_html/VERSION"
printf "<?php\nclass MlKem768 {\n\tconst BOUND_CLASS = 'JoineryMlKemBound';\n\tconst WHICH = 'alpha';\n}\n" > "$RF/var/www/html/alpha/public_html/includes/MlKem768.php"
printf "<?php\nclass MlKem768 {\n\tconst BOUND_CLASS = 'JoineryMlKemBound';\n\tconst WHICH = 'beta';\n}\n" > "$RF/var/www/html/beta/public_html/includes/MlKem768.php"
FI="$RF/etc/php/8.5/fpm/conf.d/99-joinery-ffi.ini"; FC="$RF/usr/local/lib/joinery/ffi/JoineryMlKemBound.php"
ffi() { JOINERY_HOUSEKEEPING_ROOT="$RF" JOINERY_HOUSEKEEPING_SANDBOX="$1" bash "$SCRIPT" ignored "$SF" 2>&1; }
out="$(ffi 'sudo=rules jail=answers proof=ok')"; rc=$?
chk "the three settings are written, apart from the fence (which this fixture's sudo refuses)" "$rc/$(grep -cxE 'ffi.enable=preload|opcache.preload=/usr/local/lib/joinery/ffi/preload.php|opcache.preload_user=www-data' "$FI")/$(ls "$RF/etc/systemd/system" 2>/dev/null | wc -l)" "0/3/0"
chk "the copy is the newest release's class under its other name, and parses" "$(grep -c '^class JoineryMlKemBound {$' "$FC")/$(grep -c "WHICH = 'beta'" "$FC")/$(grep -c 'class MlKem768' "$FC")/$(php -l "$FC" >/dev/null 2>&1 && echo parses)" "1/1/0/parses"
chk "the start-up file loads the copy inside a try, and parses" "$(grep -c "require \$f;" "$RF/usr/local/lib/joinery/ffi/preload.php")/$(grep -c 'catch (Throwable' "$RF/usr/local/lib/joinery/ffi/preload.php")/$(php -l "$RF/usr/local/lib/joinery/ffi/preload.php" >/dev/null 2>&1 && echo parses)" "1/1/parses"
chk "and it is said, after a restart" "$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'every site asked proved that sealing works' <<<"$out")" "1/1"
before="$(tree_sum "$RF")"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "a second run changes no file and restarts nothing" "$([ "$(tree_sum "$RF")" == "$before" ] && echo same)/$(grep -c 'would be restarted' <<<"$out")" "same/0"
printf "<?php\nclass MlKem768 {\n\tconst BOUND_CLASS = 'JoineryMlKemBound';\n\tconst WHICH = 'beta2';\n}\n" > "$RF/var/www/html/beta/public_html/includes/MlKem768.php"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "a release that changes the class replaces the copy and restarts PHP" "$(grep -c "WHICH = 'beta2'" "$FC")/$(grep -c 'would be restarted' <<<"$out")" "1/1"
printf "<?php\nclass MlKem768 {\n\tconst BOUND_CLASS = 'JoineryMlKemBound';\n\tthis does not parse\n}\n" > "$RF/var/www/html/beta/public_html/includes/MlKem768.php"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "a class that does not parse never replaces the copy in place" "$(grep -c "WHICH = 'beta2'" "$FC")/$(grep -c 'does not parse; the one in place stays' <<<"$out")/$(ls -A "$RF/usr/local/lib/joinery/ffi" | grep -c '^\.copy')" "1/1/0"
printf "<?php\nclass MlKem768 {\n\tconst BOUND_CLASS = 'JoineryMlKemBound';\n\tconst WHICH = 'beta3';\n}\n" > "$RF/var/www/html/beta/public_html/includes/MlKem768.php"
out="$(ffi 'sudo=rules jail=answers seal=failed')"; rc=$?
chk "sealing not proven: the settings are taken back, the run fails, a mark is left" "$rc/$([ -e "$FI" ] && echo written || echo none)/$(head -n 1 "$RF/var/lib/joinery/php-ffi-preload.failed" 2>/dev/null)" "1/none/0.8.800"
out="$(ffi 'sudo=rules jail=answers proof=ok')"; rc=$?
chk "and the next run on that release writes nothing" "$rc/$([ -e "$FI" ] && echo written || echo none)/$(grep -c 'the start-up binding failed its proof on this release' <<<"$out")" "0/none/1"
rm -f "$RF/var/lib/joinery/php-ffi-preload.failed"; ffi 'sudo=rules jail=answers proof=ok' >/dev/null
ffi 'sudo=rules jail=answers proof=ok' >/dev/null; touch "$RF/etc/joinery/php-sandbox.off"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "the off switch removes it" "$([ -e "$FI" ] && echo written || echo none)/$(grep -c "PHP's start-up binding was removed" <<<"$out")" "none/1"
rm -f "$RF/etc/joinery/php-sandbox.off"
JOINERY_HOUSEKEEPING_ROOT="$RF" JOINERY_HOUSEKEEPING_SANDBOX='sudo=rules jail=answers proof=ok' bash "$DV/install_tools/$(basename "$SCRIPT")" ignored "$SF" >/dev/null 2>&1
chk "a machine whose code tree is a developer's by its record gets the binding like any other" "$([ -e "$FI" ] && echo written || echo none)" "written"
rm -f "$RF/etc/joinery/php-sandbox.off"; sed -i "s/BOUND_CLASS = 'JoineryMlKemBound'/BOUND_CLASS = null/" "$RF"/var/www/html/*/public_html/includes/MlKem768.php
ffi 'sudo=rules jail=answers proof=ok' >/dev/null
chk "no site with a class that hands off: nothing is written" "$([ -e "$FI" ] && echo written || echo none)" "none"
chk "and the host report is told why" "$(cat "$RF/var/lib/joinery/php-ffi-preload.why" 2>/dev/null)" "no site here has a sealing class of root's that hands off to the start-up class"
sed -i "s/BOUND_CLASS = null/BOUND_CLASS = 'JoineryMlKemBound'/" "$RF"/var/www/html/*/public_html/includes/MlKem768.php
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "with the class back it is written again and the reason goes" "$([ -e "$FI" ] && echo written || echo none)/$([ -e "$RF/var/lib/joinery/php-ffi-preload.why" ] && echo why || echo none)" "written/none"
mkdir -p "$RF/var/www/html/gamma/public_html/includes" "$RF/var/www/html/gamma/config"; touch "$RF/var/www/html/gamma/config/Globalvars_site.php"
printf "<?php\nclass MlKem768 {\n}\n" > "$RF/var/www/html/gamma/public_html/includes/MlKem768.php"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "one set-up site whose sealing class does not hand off keeps binding as it was for the whole server (review H1)" "$([ -e "$FI" ] && echo written || echo none)/$(cat "$RF/var/lib/joinery/php-ffi-preload.why" 2>/dev/null)" "none/the site gamma has a sealing class that does not hand off to the start-up class (an older release, or a tree missing a file)"
rm -rf "$RF/var/www/html/gamma"; ffi 'sudo=rules jail=answers proof=ok' >/dev/null
echo 'broken <?php {' > "$FC"
out="$(ffi 'sudo=rules jail=answers proof=ok')"
chk "a broken copy is put back, PHP restarted, and it is said as a warning (review G2)" "$(php -l "$FC" >/dev/null 2>&1 && echo parses)/$(grep -c 'would be restarted' <<<"$out")/$(grep -c 'was missing or broken and has been put back' <<<"$out")" "parses/1/1"
printf 'beta\n' > "$RF/var/lib/joinery/php-ffi-preload.silent"
out="$(ffi 'sudo=rules jail=answers proof=ok later=ok')"
chk "a site silent when binding changed is asked by a later run and leaves the list (review H2)" "$([ -e "$RF/var/lib/joinery/php-ffi-preload.silent" ] && echo listed || echo cleared)/$(grep -c 'the site beta, silent when the change was made, now proves that sealing works' <<<"$out")" "cleared/1"
printf 'beta\n' > "$RF/var/lib/joinery/php-ffi-preload.silent"
out="$(ffi 'sudo=rules jail=answers proof=ok later=failed')"; rc=$?
chk "and one that answers without sealing takes binding back" "$rc/$([ -e "$FI" ] && echo written || echo none)/$(grep -c 'it failed its proof on release 0.8.800' "$RF/var/lib/joinery/php-ffi-preload.why")" "1/none/1"

# Under systemd a writer whose reader has gone is told, not ended, and says
# "Broken pipe" on every run. So no loop here ends early while its list is
# still being written: the list is taken whole (mapfile) and searched after.
early_loops() {
    awk '/^[ \t]*#/ { next }
        { open = /(^|[;&|{(][ \t]*|then[ \t]+|do[ \t]+|else[ \t]+)[ \t]*((while|until)[ \t]|for[ \t]+([A-Za-z_][A-Za-z0-9_]*[ \t]+in|\(\())/
          out = /(^|[^A-Za-z_-])(return|exit)([^A-Za-z_-]|$)/; brk = /(^|[^A-Za-z_-])break([^A-Za-z_-]|$)/ }
        open && /;[ \t]*done/ { if ((out || brk) && /done[ \t]+< <\(/) print NR; next }
        open { d++; at[d] = NR; early[d] = 0 }
        out { for (i = 1; i <= d; i++) early[i] = 1 }
        brk && d > 0 { early[d] = 1 }
        /^[ \t]*done([ \t]|$)/ { if (d > 0) { if (early[d] && /< <\(/) print at[d]; d-- } }' "$@" | paste -sd' '
}
chk "no loop stops half way through a list still being written (B187)" "$(early_loops "$SCRIPT")" ""
chk "  and the check sees one that does, on several lines or on one" "$(printf 'while read -r x; do\n    [ "$x" ] && break\ndone < <(list)\nwhile read -r x; do [ "$x" ] && break; done < <(list)\n' | early_loops)" "1 4"
chk "  and not one that only leaves a loop inside it" "$(printf 'while read -r x; do\n    for y in a b; do\n        [ "$x" = "$y" ] && break\n    done\ndone < <(list)\n' | early_loops)" ""

# The list of sites to ask is a list: a site with no folder of root's is said
# on the error output, never handed on as a site.
served() {  # stdout|stderr
    local d="$T/served"
    mkdir -p "$d/apache/sites-enabled" "$d/www/gate-no-such-site/config"
    : > "$d/www/gate-no-such-site/config/Globalvars_site.php"
    echo '    ServerName gate.example.com' > "$d/apache/sites-enabled/gate-no-such-site.conf"
    APACHE_DIR="$d/apache" LIST="$d/www/gate-no-such-site" bash -c '
        say() { echo "housekeeping: $*"; }
        sbx_sites() { printf "%s\n" "$LIST"; }
        eval "$(sed -n "/^sbx_served_sites() {/,/^}/p" "$1")"
        if [ "$2" = stdout ]; then sbx_served_sites 2>/dev/null; else sbx_served_sites 2>&1 >/dev/null; fi' _ "$SCRIPT" "$1"
}
chk "a site with no folder of root's is not in the list of sites to ask (B188)" "$(served stdout)" ""
chk "  and it is said, by name" "$(served stderr | grep -c 'the site gate-no-such-site has no folder of root')" "1"


echo
echo "host_housekeeping gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
