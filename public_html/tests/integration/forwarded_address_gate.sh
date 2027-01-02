#!/bin/bash
# @joinery-test
# name: forwarded_address
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/default_proxy_vhost.conf, maintenance_scripts/install_tools/default_virtualhost.conf, maintenance_scripts/install_tools/host_housekeeping.sh]
#
# A site in a container is told who its visitor is by its machine, and by
# nobody else: two Apaches of this gate's own on loopback, the machine's with
# the shipped proxy vhost and the container's with the shipped status pages.
#
#   - the address a request names for itself reaches no site;
#   - a visitor behind an edge the machine trusts arrives as themselves, also
#     where the machine cannot resolve them and passes the chain on;
#   - a program on the machine (the mail gateway) arrives as loopback, with the
#     address it names in its own header;
#   - the status pages answer the container's own loopback with counts alone,
#     and nobody who comes through the machine.
# All of it with the image's own list of proxies in the container, which a
# container has until its next start, and with the one housekeeping writes.
#
# 127.0.0.2 is another site of the machine, 127.0.0.9 an edge, 127.0.0.4 the
# gateway the machine reaches the container from. Nothing of this machine's
# Apache is read or changed.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="${FORWARDED_ADDRESS_TOOLS:-$ROOT/maintenance_scripts/install_tools}"
T=$(mktemp -d)
stop() {
    local a
    for a in host site; do [ -s "$T/$a.pid" ] && kill "$(cat "$T/$a.pid")" 2>/dev/null; done
    for _ in $(seq 50); do [ -e "$T/host.pid" ] || [ -e "$T/site.pid" ] || break; sleep 0.1; done
}
trap 'stop; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
finish() { echo "forwarded_address gate: $passed passed, $failed failed"; [ "$failed" = 0 ]; exit; }

# The lists. The image's, as its template writes it, with the other site's
# address for the site networks; and the exact one, with this container's gateway.
sed -n "/^RUN printf '%s.n' .$/,/remoteip.conf/p" "$TOOLS/Dockerfile.template" | sed -n "s/^ *'\(RemoteIP.*\)' .$/\1/p" \
    | sed 's|10.250.0.0/16|127.0.0.2/32|' > "$T/image.conf"
printf 'RemoteIPInternalProxy 127.0.0.4\n' >> "$T/image.conf"
# The edge is an internal proxy to the container here: Apache takes a loopback
# address, which this gate's edge has, from no other kind.
printf 'RemoteIPHeader X-Forwarded-For\nRemoteIPInternalProxy 127.0.0.4\nRemoteIPInternalProxy 127.0.0.1\nRemoteIPInternalProxy 127.0.0.9\n' > "$T/exact.conf"
printf 'RemoteIPInternalProxy 127.0.0.9\n' > "$T/edge.conf"
chk "the image's list is there to try" "$(grep -c '^RemoteIPInternalProxy 127.0.0.2/32$' "$T/image.conf")" "1"
# What the shipped site vhost says of the status pages, and of mod_status.
{ sed -n '/^<IfModule status_module>/,/^<\/IfModule>/p' "$TOOLS/default_virtualhost.conf"
  echo '<VirtualHost *>'
  sed -n '/^ *<IfModule authz_host_module>/,/^ *<\/IfModule>/p;/^ *<\/IfModule>/q' <(sed -n '/<IfModule authz_host_module>/,$p' "$TOOLS/default_virtualhost.conf")
  echo '</VirtualHost>'; } | sed "s|/run/php/|$T/|" > "$T/status.conf"
chk "and both status pages" "$(grep -c '<Location /\(fpm\|server\)-status>' "$T/status.conf")" "2"

common() {  # NAME MODULE...
    local m name="$1"; shift
    printf 'ServerRoot "%s"\nServerName localhost\nPidFile %s/%s.pid\nErrorLog %s/%s.log\nMutex file:%s\n' "$T" "$T" "$name" "$T" "$name" "$T"
    for m in "$@"; do printf 'LoadModule %s_module /usr/lib/apache2/modules/mod_%s.so\n' "$m" "$m"; done
}
# The container's list, and whether the machine resolves its visitors.
up() {  # image|exact resolves|passes_on
    local try lo; lo=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range); [ "$lo" -gt 3000 ] || lo=10000
    rm -f "$T/joinery-remoteip.conf"
    [ "$2" = passes_on ] || printf 'RemoteIPHeader X-Forwarded-For\nRemoteIPTrustedProxy 127.0.0.9\n' > "$T/joinery-remoteip.conf"
    for try in 1 2 3 4 5; do
        HP=$((1024 + RANDOM % (lo - 1100))); SP=$((HP + 1))
        { common site mpm_event authz_core authz_host remoteip headers status alias proxy proxy_fcgi
          echo "Listen 127.0.0.1:$SP"
          [ "$1" = image ] && echo "Include $T/image.conf" && echo "Include $T/edge.conf"
          [ "$1" = exact ] && echo "Include $T/exact.conf"
          # A server as packaged: its status page lists requests until told not to.
          echo "ExtendedStatus On"
          printf '<Location /server-status>\nSetHandler server-status\nRequire local\n</Location>\n'
          printf 'Redirect 204 /who\nHeader always set X-Visitor "expr=%%{REMOTE_ADDR}"\nHeader always set X-Program "expr=%%{HTTP:X-Joinery-Client-Ip}"\n'
          cat "$T/status.conf"; } > "$T/site.conf"
        { common host mpm_event authz_core remoteip headers rewrite ssl socache_shmcb proxy proxy_http
          printf 'Listen 127.0.0.1:%s\nProxySourceAddress 127.0.0.4\nIncludeOptional %s/joinery-remoteip.con[f]\n' "$HP" "$T"
          sed -n '/^<VirtualHost \*:80>/,/^<\/VirtualHost>/p;/^<\/VirtualHost>/q' "$TOOLS/default_proxy_vhost.conf" \
              | sed -e "s|/etc/apache2/conf-enabled|$T|g" -e "s|{{DOMAIN_NAME}}|s.test|g" -e "s|{{SITE_NAME}}|st|g" \
                  -e "s|{{PORT}}|$SP|g" -e "s|\*:80>|*:$HP>|"; } > "$T/host.conf"
        /usr/sbin/apache2 -f "$T/site.conf" -k start 2> "$T/start.err" && /usr/sbin/apache2 -f "$T/host.conf" -k start 2>> "$T/start.err" || { stop; continue; }
        for _ in $(seq 50); do [ "$(via 127.0.0.1)" ] && return 0; sleep 0.1; done
        stop
    done
    chk "both Apaches run" "$(head -c 600 "$T/start.err")" ""; finish
}
ask() { curl -s --max-time 5 -o "$T/body" "$@"; }
# The visitor the site sees when FROM asks the machine.
via() { local from="$1"; shift; ask -D - --interface "$from" "$@" "http://127.0.0.1:$HP/who" | tr -d '\r' | sed -n 's/^X-Visitor: //p'; }
page() { local from="$1" path="$2"; shift 2; ask -w '%{http_code}' --interface "$from" "$@" "http://127.0.0.1:$HP$path"; }

for list in image exact; do
    echo "=== the container's list: $list ==="
    up "$list" resolves
    chk "$list: a request that names an address arrives as who sent it" "$(via 127.0.0.2 -H 'X-Forwarded-For: 203.0.113.50')" "127.0.0.2"
    chk "$list: also when it names the machine itself" "$(via 127.0.0.2 -H 'X-Forwarded-For: 127.0.0.1')" "127.0.0.2"
    chk "$list: and when it names an IPv6 address" "$(via 127.0.0.2 -H 'X-Forwarded-For: ::1')" "127.0.0.2"
    chk "$list: a visitor behind the edge arrives as themselves" "$(via 127.0.0.9 -H 'X-Forwarded-For: 203.0.113.9')" "203.0.113.9"
    chk "$list: over IPv6 too" "$(via 127.0.0.9 -H 'X-Forwarded-For: 2001:db8::9')" "2001:db8::9"
    chk "$list: whatever they wrote before the edge" "$(via 127.0.0.9 -H 'X-Forwarded-For: 198.51.100.1, 203.0.113.9')" "203.0.113.9"
    chk "$list: the mail gateway arrives as loopback, with its program's address" \
        "$(via 127.0.0.1 -H 'X-Forwarded-For: 203.0.113.20' -H 'X-Joinery-Client-Ip: 203.0.113.20')|$(ask -D - -H 'X-Joinery-Client-Ip: 203.0.113.20' "http://127.0.0.1:$HP/who" | tr -d '\r' | sed -n 's/^X-Program: //p')" "127.0.0.1|203.0.113.20"
    chk "$list: no status page through the machine" \
        "$(page 127.0.0.2 '/fpm-status?json' -H 'X-Forwarded-For: 127.0.0.1') $(page 127.0.0.2 '/server-status?auto' -H 'X-Forwarded-For: 127.0.0.1') $(page 127.0.0.1 '/fpm-status?json') $(page 127.0.0.1 '/server-status?auto')" \
        "403 403 403 403"
    stop
done

echo "=== a machine that cannot resolve its visitors passes the chain on ==="
up image passes_on
chk "a visitor behind the edge still arrives as themselves" "$(via 127.0.0.9 -H 'X-Forwarded-For: 203.0.113.9')" "203.0.113.9"
chk "no status page either" "$(page 127.0.0.2 '/fpm-status?json' -H 'X-Forwarded-For: 127.0.0.1') $(page 127.0.0.2 '/server-status?auto' -H 'X-Forwarded-For: 127.0.0.1')" "403 403"

echo "=== the container's own reader (web_workers.sh) ==="
own() { ask -w '%{http_code}' "$@"; }
# No PHP-FPM runs here: 503 is the page's answer, 403 a refusal.
chk "PHP's count is answered, its other forms are not" \
    "$(own "http://127.0.0.1:$SP/fpm-status?json") $(own "http://127.0.0.1:$SP/fpm-status") $(own "http://127.0.0.1:$SP/fpm-status?json&full")" "503 403 403"
chk "Apache's count is answered" "$(own "http://127.0.0.1:$SP/server-status?auto") $(grep -cE '^(BusyWorkers|IdleWorkers|Scoreboard): ' "$T/body")" "200 3"
own "http://127.0.0.1:$SP/server-status" > /dev/null
chk "and no request is listed" "$(grep -c 'GET /' "$T/body")" "0"
chk "not to a visitor a proxy on this machine names" "$(own -H 'X-Forwarded-For: 203.0.113.9' "http://127.0.0.1:$SP/server-status?auto")" "403"
finish
