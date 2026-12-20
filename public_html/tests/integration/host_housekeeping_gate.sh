#!/bin/bash
# @joinery-test
# name: host_housekeeping
# tier: safe
# env: any
# needs: []
# timeout: 60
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
out5="$(JOINERY_HOUSEKEEPING_ROOT="$R5" bash "$SCRIPT" 2>&1)"
chk "the network's IPv4 and IPv6 gateways and loopback are the internal proxies, nothing else" \
    "$(sed -n 's/^RemoteIPInternalProxy //p' "$R5/etc/apache2/conf-available/joinery-remoteip.conf" | paste -sd ' ')" "10.250.17.1 fd00:250:17:0:0:0:0:1 127.0.0.1"
chk "no Docker default bridge range is trusted" "$(grep -c '172\.17' "$R5/etc/apache2/conf-available/joinery-remoteip.conf")" "0"
chk "the address-selection table puts IPv6 first from a private address" \
    "$(grep -c '^label fc00::/7' "$R5/etc/gai.conf")|$(grep -c '^label ::/0 *1$' "$R5/etc/gai.conf")|$(grep -c '^label ::ffff:0:0/96 *4$' "$R5/etc/gai.conf")" "0|1|1"
chk "says which gateways it trusts" "$(echo "$out5" | grep -c 'gateway 10.250.17.1 fd00:250:17:0:0:0:0:1 internal')" "1"
R5b="$T/container_noroute"
mkdir -p "$R5b/etc/apache2/conf-available"
touch "$R5b/.dockerenv"
out5b="$(JOINERY_HOUSEKEEPING_ROOT="$R5b" bash "$SCRIPT" 2>&1)"
chk "a container with no route trusts only loopback, and says so" \
    "$(sed -n 's/^RemoteIPInternalProxy //p' "$R5b/etc/apache2/conf-available/joinery-remoteip.conf" | paste -sd ' ')|$(echo "$out5b" | grep -c 'no default route')" "127.0.0.1|1"
chk "a bare-metal host gets no address-selection table" "$( [ ! -e "$R2/etc/gai.conf" ] && echo none )" "none"
chk "the edge ranges are trusted here too (the host appends to the chain)" "$(sed -n 's/^RemoteIPTrustedProxy //p' "$R5/etc/apache2/conf-available/joinery-remoteip.conf")" "$want_ranges"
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
    chk "no configuration error" "$(echo "$dump" | grep -cE '^[0-9]{4}-[0-9]{2}-[0-9]{2} .* (ERROR|CRITICAL) ')" "0"
else
    echo "== fail2ban-client not installed here: the parse check is skipped =="
fi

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

echo "=== Host files: written when absent, never over an owner's edit ==="
RH="$T/hostfiles"
mkdir -p "$RH/etc/apache2/mods-available" "$RH/etc/php/8.3/fpm" "$RH/etc/php/8.1/fpm" "$RH/usr/lib/php/8.3"
printf 'upload_max_filesize = 2M\nmemory_limit = 128M\n;date.timezone =\n;extension=pdo_pgsql\n' > "$RH/usr/lib/php/8.3/php.ini-production"
printf 'memory_limit = 999M\n' > "$RH/etc/php/8.1/fpm/php.ini"
out="$(JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" 2>&1)"
chk "mpm_event.conf absent: written" "$(grep -c '^MaxRequestWorkers       50$' "$RH/etc/apache2/mods-available/mpm_event.conf" 2>/dev/null)" "1"
chk "the journal cap absent: written" "$(grep -c '^SystemMaxUse=100M$' "$RH/etc/systemd/journald.conf.d/size-limit.conf" 2>/dev/null)" "1"
chk "php.ini absent: rebuilt from php.ini-production and tuned" "$(grep -cE '^(upload_max_filesize = 32M|date.timezone = UTC)$' "$RH/etc/php/8.3/fpm/php.ini" 2>/dev/null)" "2"
chk "the tuning leaves the PostgreSQL extensions to conf.d" "$(grep -c '^;extension=pdo_pgsql$' "$RH/etc/php/8.3/fpm/php.ini" 2>/dev/null)" "1"
chk "a php.ini that exists keeps its own settings" "$(grep -c '^memory_limit = 999M$' "$RH/etc/php/8.1/fpm/php.ini")" "1"
chk "and gains only ffi.enable = On (post-quantum sealing), upload progress off (CVE-2026-115560) and a two-hour session lifetime" "$(grep -vcE '^(memory_limit = 999M|\[ffi\]|ffi\.enable = On|\[Session\]|session\.upload_progress\.enabled = Off|session\.gc_maxlifetime = 7200|)$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^ffi.enable = On$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^session.upload_progress.enabled = Off$' "$RH/etc/php/8.1/fpm/php.ini"):$(grep -c '^session.gc_maxlifetime = 7200$' "$RH/etc/php/8.1/fpm/php.ini")" "0:1:1:1"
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
chk "session.gc_maxlifetime = 1440 is raised to 7200 in place" "$(grep -c '^session.gc_maxlifetime = 7200$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '1440' "$RH/etc/php/8.3/fpm/php.ini")" "1:0"
printf 'upload_max_filesize = 64M\nffi.enable = On\nsession.upload_progress.enabled = Off\nsession.gc_maxlifetime = 86400\n' > "$RH/etc/php/8.3/fpm/php.ini"
JOINERY_HOUSEKEEPING_ROOT="$RH" bash "$SCRIPT" >/dev/null 2>&1
chk "an owner's longer session lifetime is kept" "$(grep -c '^session.gc_maxlifetime = 86400$' "$RH/etc/php/8.3/fpm/php.ini"):$(grep -c '7200' "$RH/etc/php/8.3/fpm/php.ini")" "1:0"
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
    "$(grep -cxE 'net.ipv4.conf.all.rp_filter = 1|net.ipv4.conf.all.accept_redirects = 0|net.ipv6.conf.all.accept_redirects = 0|net.ipv4.conf.all.send_redirects = 0|net.ipv4.conf.all.accept_source_route = 0|net.ipv4.tcp_syncookies = 1' "$SN")" "6"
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

PG="$T/pg-open"; mkpg "$PG" '*' 'local   all             postgres                                md5\nhost    all             all             127.0.0.1/32            md5\nhost    all             all             0.0.0.0/0               md5\nhost    all             all             ::/0                    md5\ninclude_dir extra.d\n'
out="$(JOINERY_HOUSEKEEPING_ROOT="$PG" bash "$SCRIPT" x "$T/pg-open-site" 2>&1)"
chk "an open standalone server loses every network rule and include" "$(grep -cE '0\.0\.0\.0/0|::/0|include_dir' "$PG/etc/postgresql/16/main/pg_hba.conf")" "0"

chk "and keeps its local and loopback rules" "$(grep -cE '^(local|host +all +all +127\.0\.0\.1/32)' "$PG/etc/postgresql/16/main/pg_hba.conf")" "2"
chk "the original is kept beside it" "$(grep -c '0\.0\.0\.0/0' "$PG/etc/postgresql/16/main/pg_hba.conf.pre-local-only")" "1"
chk "and PostgreSQL is restarted onto localhost" "$(printf '%s\n' "$out" | grep -c "was listening on '\*': restarting it on localhost only")" "1"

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

echo "=== PHP's workers and PostgreSQL's memory follow the machine (specs/php_fpm_sizing_bare_metal.md WP4) ==="
MT="$T/metal"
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

echo
echo "host_housekeeping gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
