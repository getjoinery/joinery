#!/bin/bash
# @joinery-test
# name: dns_server_update
# tier: safe
# parallel: true
# env: any
# needs: []
# slow: true
# timeout: 120
# covers: [public_html/plugins/dns_filtering/provisioning/dns_server_update.sh, public_html/plugins/dns_filtering/provisioning/install_dns_server.sh]
#
# A DNS server keeps its DNS program and its Caddy at the released version by
# itself (specs/dns_servers_update_themselves.md WP3): in its quiet hours, one
# server at a time, the new program tried beside the running one, and the old
# one put back when the new one does not serve. Every row of the spec's § 5 is
# a case here.
#
# Driven unprivileged under DNS_UPDATE_ROOT. The two programs are small scripts
# that say how they behave; `systemctl restart` makes the file in place the one
# that runs, and curl answers from the one that runs.
#
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../provisioning" && pwd)"
SCRIPT="$HERE/dns_server_update.sh"
INSTALLER="$HERE/install_dns_server.sh"
if [ "$(id -u)" = "0" ]; then
    echo "  SKIP: run unprivileged; as root the fixture root is ignored"
    echo "RESULT: 0 passed, 0 failed"; exit 0
fi
T="$(mktemp -d /var/tmp/dns-server-update-gate.XXXXXX)"
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
mkdir -p "$T/bin"
export UPGRADE_SERVER=https://upgrade.invalid DNS_UPDATE_POLL=0.02 DNS_UPDATE_WAIT=1
TOKEN=cf-token-of-the-gate-0123456789

# --- the stand-ins -----------------------------------------------------------------
cat > "$T/bin/curl" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/curl_calls"
out=/dev/null; w=0; url="${@: -1}"
while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift ;; -w) w=1; shift ;; esac; shift; done
answer() {  # CODE FILE
    [ -n "$2" ] && [ -f "$2" ] && cat "$2" > "$out"
    [ "$w" = 1 ] && printf '%s' "$1"
    [ "$1" != 000 ]
}
case "$url" in
    */utils/upgrade\?serve-upgrade=1)
        [ -s "$S/released" ] || exit 7
        printf '{"published_plugins":[{"name":"store","version":"9.9.9"},{"name":"dns_filtering","version":"%s"}]}' "$(cat "$S/released")" > "$out" ;;
    */utils/publish_theme\?download=dns_filtering\&type=plugin)
        [ -f "$S/package.tar.gz" ] || exit 22
        cp "$S/package.tar.gz" "$out" ;;
    http://127.0.0.1:8053/health)
        [ -f "$S/running/scrolldaddy-dns" ] || { answer 000 ""; exit 7; }
        code="$(bash "$S/running/scrolldaddy-dns" health "$S/body")"
        answer "${code/endless/200}" "$S/body" || exit 7
        [ "$code" != endless ] || exit 63 ;;
    https://dns.example.test/health)
        [ -f "$S/running/caddy" ] && bash "$S/running/caddy" serves || { answer 000 ""; exit 35; }
        answer 200 "" ;;
    https://dns2.example.test/health)
        cp "$DNS_UPDATE_ROOT/var/lib/scrolldaddy-update/update.json" "$S/record_at_peer_look" 2> /dev/null
        [ -f "$S/peer_leaves" ] && [ -f "$S/primed" ] && { answer 000 ""; exit 7; }
        answer "$(cat "$S/peer_code")" "$S/peer" || exit 7 ;;
    *) exit 6 ;;
esac
EOF
cat > "$T/bin/systemctl" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/systemctl_calls"
R="$DNS_UPDATE_ROOT"
case "$1" in
    restart)
        mkdir -p "$S/running"
        cat "$R/var/lib/scrolldaddy-update/swapping."* > "$S/swapping_at_restart" 2> /dev/null
        case "$2" in
            scrolldaddy-dns) cp "$R/usr/local/bin/scrolldaddy-dns" "$S/running/scrolldaddy-dns" ;;
            caddy) cp "$R/usr/bin/caddy" "$S/running/caddy" ;;
        esac ;;
    is-active)
        case "${@: -1}" in
            scrolldaddy-dns) [ -f "$S/running/scrolldaddy-dns" ] && ! grep -q '^# dies$' "$S/running/scrolldaddy-dns" ;;
            caddy) [ -f "$S/running/caddy" ] && ! grep -q '^# dies$' "$S/running/caddy" ;;
            *) [ -f "$S/timer_on" ] ;;
        esac; exit $? ;;
    is-enabled)
        case "${@: -1}" in scrolldaddy-dns) [ ! -f "$S/switched_off" ] ;; *) [ -f "$S/timer_on" ] ;; esac; exit $? ;;
    show) grep -q '^# restarts$' "$S/running/scrolldaddy-dns" && echo 3 || echo 0 ;;
    cat) printf '[Service]\nUser=caddy\n[Service]\nEnvironment="CF_API_TOKEN=%s"\n' "$TOKEN" ;;
    enable) touch "$S/timer_on" ;;
    disable) rm -f "$S/timer_on" ;;
esac
exit 0
EOF
cat > "$T/bin/systemd-run" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/prime_calls"
while [ $# -gt 0 ]; do case "$1" in -p) shift 2 ;; --*) shift ;; *) break ;; esac; done
exec "$@"
EOF
# It is started with an environment of its own, so it finds the server by the
# program it is asked to run: .../rN/usr/bin/caddy.new.
cat > "$T/bin/runuser" <<'EOF'
#!/bin/bash
r="${4%/usr/bin/caddy.new}"
echo "$*" >> "$(dirname "$r")/s${r##*/r}/runuser_calls"
shift 3
exec "$@"
EOF
cat > "$T/bin/getent" <<'EOF'
#!/bin/bash
printf '%s STREAM %s\n' "$(cat "$S/peer_ip")" "$2"
EOF
cat > "$T/bin/ip" <<'EOF'
#!/bin/bash
echo "1.1.1.1 via 192.0.2.1 dev eth0 src $(cat "$S/own_ip") uid 0 \    cache"
EOF
cat > "$T/bin/joinery-agent" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/agent_calls"
[ -f "$2/plugin.json" ] && [ ! -f "$S/bad_signature" ] && [[ "$2" = */public_html/plugins/dns_filtering ]] \
    && { echo "signed: dns_filtering"; exit 0; }
echo "altered: dns_filtering: plugin.json is not what was signed"; exit 1
EOF
# A full disk, for the one copy that matters: the previous program's way back.
cat > "$T/bin/install" <<EOF
#!/bin/bash
[ -f "\$S/full" ] && [[ "\$*" = *"/previous/"*".new" ]] && { echo "install: No space left on device" >&2; exit 1; }
exec $(command -v install) "\$@"
EOF
chmod 755 "$T/bin/"*
export PATH="$T/bin:$PATH" TOKEN

# --- the two programs ----------------------------------------------------------------
# $S/slow holds the version that does not serve while a swap or a put-back is unfinished.
# FLAGS, one per line: noprime (cannot fill its cache), dies, dieslater, restarts,
# degraded, endless, missing (runs without a list), othersays (says another version).
dns_program() {  # FILE VERSION [FLAG...]
    local f="$1" v="$2"; shift 2
    { echo '#!/bin/bash'; printf '# %s\n' "$@"; echo "V=$v"; cat <<'EOF'
has() { grep -q "^# $1\$" "$0"; }
slow() { [ "$V" = "$(cat "$S/slow" 2> /dev/null)" ] && [ -f "$DNS_UPDATE_ROOT/var/lib/scrolldaddy-update/swapping.$1" ]; }
case "$1" in
    --version) echo "scrolldaddy-dns $V" ;;
    --prime)
        touch "$S/primed"
        has noprime && [ "${2:-}" != --allow-missing ] && { echo "a list could not be downloaded" >&2; exit 1; }
        has killed && kill -9 $$
        exit 0 ;;
    health)
        missing='[]'; has missing && missing='["https://lists.example/x"]'
        has othersays && V=9.9.9
        printf '{"status":"ok","version":"%s","blocklists_missing":%s}' "$V" "$missing" > "$2"
        # up for four looks, more than an old program needs, and then gone
        slow dns && { echo 000; exit; }
        has dieslater && { echo x >> "$S/looks"; [ "$(grep -c x "$S/looks")" -lt 4 ] || echo '# dies' >> "$0"; }
        has endless && { echo endless; exit; }   # curl cuts it off, and says 200
        has degraded && echo 503 || echo 200 ;;
esac
EOF
    } > "$f"; chmod 755 "$f"
}
# FLAGS: nomodule, badconfig, silent (runs but does not answer), dies.
caddy_program() {  # FILE VERSION [FLAG...]
    local f="$1" v="$2"; shift 2
    { echo '#!/bin/bash'; printf '# %s\n' "$@"; echo "V=$v TOKEN=$TOKEN"; cat <<'EOF'
has() { grep -q "^# $1\$" "$0"; }
slow() { [ "$V" = "$(cat "$S/slow" 2> /dev/null)" ] && [ -f "$DNS_UPDATE_ROOT/var/lib/scrolldaddy-update/swapping.$1" ]; }
case "$1" in
    version) echo "v$V h1:abc=" ;;
    list-modules) echo http; has nomodule || echo dns.providers.cloudflare ;;
    validate)
        [ "${CF_API_TOKEN:-}" = "$TOKEN" ] || { echo "no token" >&2; exit 1; }
        has badconfig && { echo "Error: unknown directive near $CF_API_TOKEN" >&2; exit 1; }
        exit 0 ;;
    serves) has silent && exit 1; slow caddy && exit 1; exit 0 ;;
esac
EOF
    } > "$f"; chmod 755 "$f"
}

# --- a server, and a package -------------------------------------------------------------
NOW0="$(date -u -d '2027-01-10 06:15:00' +%s)"
clock() { export DNS_UPDATE_NOW=$(( NOW0 + $1 )); }   # seconds after 06:15 UTC
server() {  # a new one: DNS program 2.1.0, Caddy 2.11.9, reboots at 10:00, has a peer with the lower address
    n=$((n+1)); export S="$T/$group/s$n" DNS_UPDATE_ROOT="$T/$group/r$n"; R="$DNS_UPDATE_ROOT"
    mkdir -p "$S" "$R/etc/scrolldaddy" "$R/etc/caddy" "$R/usr/local/bin" "$R/usr/bin" "$R/etc/systemd/system" "$R/var/lib"
    printf 'SCD_JOINERY_SITES="https://site.example|a|b"\nSCD_DOH_PORT=8053\nSCD_PEER_URL=https://dns2.example.test/\n' > "$R/etc/scrolldaddy/scrolldaddy.env"
    echo 10:00 > "$R/etc/scrolldaddy/reboot_time"
    printf '# scrolldaddy-dns — managed\ndns.example.test {\n}\ndns1.example.test {\n}\n' > "$R/etc/caddy/Caddyfile"
    dns_program "$R/usr/local/bin/scrolldaddy-dns" 2.1.0
    caddy_program "$R/usr/bin/caddy" 2.11.9
    echo "unit one" > "$R/etc/systemd/system/scrolldaddy-dns.service"
    systemctl restart scrolldaddy-dns; systemctl restart caddy
    : > "$S/systemctl_calls"; : > "$S/curl_calls"
    echo 203.0.113.9 > "$S/own_ip"; echo 203.0.113.5 > "$S/peer_ip"
    echo 200 > "$S/peer_code"; echo '{"status":"ok"}' > "$S/peer"
    clock 0
    BIN="$R/usr/local/bin/scrolldaddy-dns"; CADDY="$R/usr/bin/caddy"; ST="$R/var/lib/scrolldaddy-update"
}
package() {  # VERSION [DNS_VERSION FLAGS] : the released package; Caddy as in $CADDY_NEW when set
    local v="$1" d="$S/build/$1/dns_filtering"; shift
    mkdir -p "$d/provisioning/dns-server-bin" "$d/provisioning/caddy-bin"
    printf '{"version":"%s"}\n' "$v" > "$d/plugin.json"
    # shellcheck disable=SC2086
    dns_program "$d/provisioning/dns-server-bin/scrolldaddy-dns-$(uname -m)" ${*:-2.1.0}
    # shellcheck disable=SC2086
    caddy_program "$d/provisioning/caddy-bin/scrolldaddy-caddy-$(uname -m)" ${CADDY_NEW:-2.11.9}
    echo "unit one" > "$d/provisioning/scrolldaddy-dns.service"
    echo "example env" > "$d/provisioning/scrolldaddy.env.example"; echo '{}' > "$d/provisioning/dns.json.example"
    tar -C "$S/build/$v" -czf "$S/package.tar.gz" dns_filtering
    echo "$v" > "$S/released"
}
run() { bash "$SCRIPT" "$@" > "$S/out" 2>&1; echo $?; }
said() { python3 -I -c 'import json,sys; print("|".join(str(json.load(open(sys.argv[1])).get(k,"")) for k in sys.argv[2:]))' "$ST/update.json" "$@"; }
runs() { bash "$S/running/scrolldaddy-dns" --version | cut -d' ' -f2; }
runs_caddy() { bash "$S/running/caddy" version | cut -d' ' -f1; }
restarts() { grep -c "^restart $1\$" "$S/systemctl_calls"; }

# Each group has servers of its own, so they run side by side.
group_hours() {
echo "not a DNS server"
server; rm -f "$R/etc/scrolldaddy/scrolldaddy.env"; package 1.0.1 2.2.0
chk "nothing is done" "$(run run)|$(ls "$R/var/lib")|$(runs)" "0||2.1.0"

echo "a newer package with both programs new"
server; CADDY_NEW=2.12.0 package 1.0.1 2.2.0
chk "the timer's look succeeds" "$(run run)" "0"
chk "both new programs run" "$(runs)|$(runs_caddy)" "2.2.0|v2.12.0"
chk "each was restarted once" "$(restarts scrolldaddy-dns)|$(restarts caddy)" "1|1"
chk "the record says so" "$(said state package taken caddy reason)" "current|1.0.1|2027-01-10T06:15:00Z|2.12.0|"
chk "anyone may read the record, and nothing else in the folder" "$(stat -c %a "$ST/update.json")|$(find "$ST" -mindepth 1 -maxdepth 1 -perm /077 -printf '%f ')" "644|update.json "
chk "the new program filled its cache as the service's user, first to go when memory is short" \
    "$(grep -c -- "-p User=scrolldaddy .*-p EnvironmentFile=$R/etc/scrolldaddy/scrolldaddy.env .*-p OOMScoreAdjust=1000 .*scrolldaddy-dns.new --prime$" "$S/prime_calls")" "1"
chk "the agent checked the package" "$(cat "$S/agent_calls")" "verify-package $ST/package/public_html/plugins/dns_filtering"
chk "Caddy was asked as its own user" "$(grep -cv '^-u caddy -- ' "$S/runuser_calls")" "0"
chk "no command line holds the Cloudflare token" "$(cat "$S"/*_calls | grep -c "$TOKEN")" "0"
chk "nothing is left behind" "$(ls "$ST" "$R/usr/local/bin" "$R/usr/bin" | grep -cE 'work|\.new|swapping|^package$')" "0"
chk "the examples are the package's" "$(cat "$R/etc/scrolldaddy/scrolldaddy.env.example")" "example env"
clock 600; : > "$S/curl_calls"
chk "fifteen minutes later nobody is asked" "$(run run)|$(grep -c upgrade.invalid "$S/curl_calls")|$(said state checked)" "0|0|current|2027-01-10T06:25:00Z"
clock 3700
chk "an hour later the release server is" "$(run run)|$(grep -c upgrade.invalid "$S/curl_calls")|$(grep -c publish_theme "$S/curl_calls")" "0|1|0"

echo "a package that changes neither program"
server; package 1.0.1
chk "it is taken with no restart and no turn to wait for" "$(echo 203.0.113.1 > "$S/own_ip"; run run)|$(said state package)|$(grep -c restart "$S/systemctl_calls")" "0|current|1.0.1|0"

echo "only Caddy is new"
server; CADDY_NEW=2.12.0 package 1.0.1
chk "only Caddy is restarted" "$(run run)|$(restarts scrolldaddy-dns)|$(restarts caddy)|$(runs_caddy)" "0|0|1|v2.12.0"

echo "only the unit file is new"
server; package 1.0.1; echo "unit two" > "$S/build/1.0.1/dns_filtering/provisioning/scrolldaddy-dns.service"; tar -C "$S/build/1.0.1" -czf "$S/package.tar.gz" dns_filtering
chk "it is put in, and the service restarted" "$(run run)|$(cat "$R/etc/systemd/system/scrolldaddy-dns.service")|$(grep -c daemon-reload "$S/systemctl_calls")|$(restarts scrolldaddy-dns)" "0|unit two|1|1"

echo "the hours"
server; package 1.0.1 2.2.0
for t in 05:45 09:45 10:00 15:00 23:59; do
    export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 $t:00" +%s)"
    chk "at $t, with the reboot at 10:00, the timer does nothing" "$(run run)|$(runs)|$(ls "$ST" | grep -c update.json)" "0|2.1.0|0"
done
export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 15:00:00" +%s)"
chk "asked by hand at 15:00, it updates" "$(run now)|$(runs)" "0|2.2.0"
server; package 1.0.1 2.2.0; echo 01:00 > "$R/etc/scrolldaddy/reboot_time"; export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 22:30:00" +%s)"
chk "the hours reach over midnight" "$(run run)|$(runs)" "0|2.2.0"

echo "held"
server; package 1.0.1 2.2.0; touch "$R/etc/scrolldaddy/hold_updates"
chk "the timer changes nothing and says so" "$(run run)|$(runs)|$(said state)|$(grep -c upgrade.invalid "$S/curl_calls")" "0|2.1.0|held|0"
chk "nor does somebody's 'now'" "$(run now)|$(runs)" "1|2.1.0"
rm -f "$R/etc/scrolldaddy/hold_updates"; export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 15:00:00" +%s)"
chk "lifted, it is no longer said to be held" "$(run run)|$(said state reason)|$(runs)" "0|waiting|window|2.1.0"
}

group_package() {
echo "the release server"
server
chk "down: nothing changes, and since when is kept" "$(run run)|$(said state reason since)" "0|cannot_look|server|2027-01-10T06:15:00Z"
clock 7200
chk "  still down two hours later" "$(run run)|$(said state since checked)" "0|cannot_look|2027-01-10T06:15:00Z|2027-01-10T08:15:00Z"
package 1.0.1 2.2.0; rm -f "$S/package.tar.gz"
chk "names a package it cannot send" "$(run run)|$(said state reason since)|$(runs)" "0|cannot_look|download|2027-01-10T06:15:00Z|2.1.0"
echo 'x; rm -rf /' > "$S/released"; clock 11000
chk "says something that is no version" "$(run run)|$(said state reason)" "0|cannot_look|server"

echo "a package the agent refuses"
server; package 1.0.1 2.2.0; touch "$S/bad_signature"
chk "nothing is changed, and it is said at once" "$(run run)|$(said state reason)|$(runs)|$(ls "$ST" | grep -c '^package$')" "0|refused|signature|2.1.0|0"
server; package 1.0.1 2.2.0; ln -s /etc/passwd "$S/build/1.0.1/dns_filtering/evil"; tar -C "$S/build/1.0.1" -czf "$S/package.tar.gz" dns_filtering
chk "a package with a link in it is refused before anybody reads it" "$(run run)|$(said state reason)|$(ls "$S" | grep -c agent_calls)" "0|refused|signature|0"
server; package 1.0.1 2.2.0; truncate -s 9M "$S/build/1.0.1/dns_filtering/zeros"; tar -C "$S/build/1.0.1" -czf "$S/package.tar.gz" dns_filtering
export DNS_UPDATE_UNPACKED_MAX=8000000
chk "a small file that unpacks to too much is refused before it is unpacked" "$(run run)|$(said state reason)|$(runs)|$(ls "$S" | grep -c agent_calls)|$(ls "$ST" | grep -cE 'work|^package$')|$(grep -c 'unpacks to more than 8 MB' "$S/out")" "0|refused|size|2.1.0|0|0|1"
server; package 1.0.1 2.2.0; truncate -s 9M "$S/build/1.0.1/dns_filtering/zeros"; tar -C "$S/build/1.0.1" -S -czf "$S/package.tar.gz" dns_filtering
chk "and so is one with a file that is all hole" "$(run run)|$(said state reason)|$(ls "$S" | grep -c agent_calls)|$(grep -c 'holds more than 8 MB' "$S/out")" "0|refused|size|0|1"
unset DNS_UPDATE_UNPACKED_MAX
server; package 1.0.1 2.2.0; rm "$S/build/1.0.1/dns_filtering/provisioning/caddy-bin/"*; tar -C "$S/build/1.0.1" -czf "$S/package.tar.gz" dns_filtering
chk "a signed package with no program for this machine changes nothing" "$(run run)|$(said state reason)|$(runs)" "0|refused|no_program|2.1.0"

echo "never older"
server; package 1.0.2 2.2.0; run run > /dev/null; clock 4000
package 1.0.1 2.1.5
chk "a lower released version is refused" "$(run run)|$(said state reason package)|$(runs)" "0|refused|older|1.0.2|2.2.0"
echo 1.0.3 > "$S/released"; clock 8000
chk "and so is an older package sent under a newer number" "$(run run)|$(said state reason package)|$(runs)" "0|refused|older|1.0.2|2.2.0"
}

group_prime() {
echo "the new program cannot fill its cache, or fails its own check"
server; package 1.0.1 2.2.0 noprime
chk "the running one is never stopped" "$(run run)|$(said state reason)|$(runs)|$(grep -c restart "$S/systemctl_calls")" "0|not_ready|prime|2.1.0|0"
: > "$S/prime_calls"; clock 900
chk "it is not tried again within the hour" "$(run run)|$(grep -c . "$S/prime_calls")" "0|0"
clock 3700
chk "and is an hour later, from the package it has" "$(run run)|$(grep -c . "$S/prime_calls")|$(grep -c publish_theme "$S/curl_calls")" "0|1|1"
server; package 1.0.1 2.2.0 killed
chk "stopped for want of memory: the same" "$(run run)|$(said state reason)|$(runs)" "0|not_ready|prime|2.1.0"
server; dns_program "$BIN" 2.1.0 missing; systemctl restart scrolldaddy-dns; package 1.0.1 2.2.0 noprime
chk "a list the running one already does without does not stop it" "$(run run)|$(runs)" "0|2.2.0"
}

group_down() {
echo "it does not stay up after the swap"
for how in dies dieslater restarts; do
    server; package 1.0.1 2.2.0 "$how"
    began=$SECONDS
    chk "$how: the old one is back, and without waiting" "$(DNS_UPDATE_WAIT=20 run run)|$(said state reason tried package)|$(runs)|$(cmp -s "$BIN" "$S/running/scrolldaddy-dns" && echo same)|$([ $(( SECONDS - began )) -lt 10 ] && echo soon)" "0|rolled_back|dns_once|1.0.1||2.1.0|same|soon"
done
}

group_swap() {
echo "it does not serve after the swap"
for how in degraded endless othersays; do
    server; package 1.0.1 2.2.0 "$how"
    chk "$how: the old one is back" "$(run run)|$(said state reason tried package)|$(runs)|$(cmp -s "$BIN" "$S/running/scrolldaddy-dns" && echo same)" "0|rolled_back|dns_once|1.0.1||2.1.0|same"
done
: > "$S/prime_calls"; clock 3700
chk "it is not tried again that night" "$(run run)|$(said state)|$(grep -c . "$S/prime_calls")" "0|rolled_back|0"
CADDY_NEW=2.12.0 package 1.0.2 2.2.0 othersays; clock 8000
chk "nor from a later package that still carries it, whose new Caddy goes in" "$(run run)|$(said state reason tried)|$(runs)|$(runs_caddy)|$(grep -c . "$S/prime_calls")" "0|rolled_back|dns_once|1.0.2|2.1.0|v2.12.0|0"
CADDY_NEW=2.12.0 package 1.0.3 2.2.1; clock 11610
chk "the next good one goes in" "$(run run)|$(said state tried package)|$(runs)" "0|current||1.0.3|2.2.1"
}

group_putback() {
local kind other
echo "the old one cannot be put back at first"
for kind in dns caddy; do
    server; other=caddy; [ "$kind" = caddy ] && other=scrolldaddy-dns
    if [ "$kind" = dns ]; then package 1.0.1 2.2.0 dies; else CADDY_NEW="2.12.0 dies" package 1.0.1; fi
    inplace() { if [ "$kind" = dns ]; then bash "$BIN" --version | cut -d' ' -f2; else bash "$CADDY" version | cut -d' ' -f1; fi; }
    old=2.1.0; new=2.2.0; [ "$kind" = caddy ] && { old=v2.11.9; new=v2.12.0; }
    touch "$S/full"
    chk "$kind, the disk is full: said as down" "$(run run)|$(said state reason tried)|$(inplace)" "0|rolled_back|${kind}_down|1.0.1|$new"
    clock 900; chk "$kind, still full: still said, and tried again" "$(run run)|$(said state reason)|$(grep -c 'update: putting the previous' "$S/out")" "0|rolled_back|${kind}_down|1"
    chk "$kind, by hand it is no success" "$(run now)|$(grep -c 'WARNING - the '"$kind"' program does not serve here' "$S/out")" "1|1"
    rm "$S/full"; touch "$R/etc/scrolldaddy/hold_updates"; export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 15:00:00" +%s)"; : > "$S/systemctl_calls"
    chk "$kind, held since: somebody is at work there, so it is left alone, and still said as down" "$(run run)|$(said state reason)|$(inplace)|$(grep -c restart "$S/systemctl_calls")" "0|rolled_back|${kind}_down|$new|0"
    rm "$R/etc/scrolldaddy/hold_updates"; touch "$S/switched_off"
    chk "$kind, the service switched off: the same" "$(run run)|$(said state reason)|$(inplace)|$(grep -c restart "$S/systemctl_calls")" "0|rolled_back|${kind}_down|$new|0"
    rm "$S/switched_off"
    chk "$kind, room again: the old one is back at the next look, whatever the hour" "$(run run)|$(inplace)|$(ls "$ST" | grep -c swapping)|$(grep -c 'is back and serving' "$S/out")" "0|$old|0|1"
    chk "$kind, then nothing more is restarted, and it is said to be tried once more" "$(: > "$S/systemctl_calls"; run run)|$(said state reason again)|$(inplace)|$(grep -c restart "$S/systemctl_calls")" "0|rolled_back|${kind}_once|2027-01-10T18:15:00Z|$old|0"
done

}

group_slowback() {
local kind
echo "the old one is back but slow to serve"
for kind in dns caddy; do
    server
    if [ "$kind" = dns ]; then package 1.0.1 2.2.0 dies; echo 2.1.0 > "$S/slow"
    else CADDY_NEW="2.12.0 dies" package 1.0.1; echo 2.11.9 > "$S/slow"; fi
    [ "$kind" = caddy ] || { sed -i 's/^        slow dns .*$/        slow dns \&\& { echo endless; exit; }/' "$BIN"; systemctl restart scrolldaddy-dns; }   # no whole answer is no answer
    chk "$kind: said as down" "$(run run)|$(said state reason)" "0|rolled_back|${kind}_down"
    rm "$S/slow"; clock 900; : > "$S/systemctl_calls"
    chk "$kind: it serves by the next look, which says so and restarts nothing" "$(run run)|$(said state reason tried)|$(runs)|$(runs_caddy)|$(ls "$ST" | grep -c swapping)|$(grep -c restart "$S/systemctl_calls")" "0|rolled_back|${kind}_once|1.0.1|2.1.0|v2.11.9|0|0"
done

echo "the old one never serves again, and a newer package comes"
server; package 1.0.1 2.2.0 dies; echo 2.1.0 > "$S/slow"; run run > /dev/null
package 1.0.2 2.2.1 noprime; clock 3700
chk "dns: it goes in, though a list cannot be downloaded" "$(run run)|$(said state reason tried package)|$(runs)|$(ls "$ST" | grep -c swapping)" "0|current|||1.0.2|2.2.1|0"
server; CADDY_NEW="2.12.0 silent" package 1.0.1; echo 2.11.9 > "$S/slow"; run run > /dev/null
CADDY_NEW=2.12.1 package 1.0.2; clock 3700
chk "caddy: it goes in" "$(run run)|$(said state reason tried package)|$(runs_caddy)|$(ls "$ST" | grep -c swapping)" "0|current|||1.0.2|v2.12.1|0"
server; package 1.0.1 2.2.0 dies; touch "$S/full"; run run > /dev/null
package 1.0.2 2.2.1 degraded; clock 3700; : > "$S/prime_calls"
chk "one that does not serve either: the program kept is still the last good one" "$(run run)|$(said state reason tried)|$(bash "$ST/previous/scrolldaddy-dns" --version)" "0|rolled_back|dns_down|1.0.2|scrolldaddy-dns 2.1.0"
rm "$S/full"; clock 4600
chk "  and it goes back" "$(run run)|$(said state reason tried)|$(runs)" "0|rolled_back|dns_once|1.0.2|2.1.0"
}

group_samebad() {
local kind record
echo "a newer package carries the bad program that is still in place, the disk being full"
for kind in dns caddy; do
    bad() { if [ "$kind" = dns ]; then package "$1" 2.2.0 dies; else CADDY_NEW="2.12.0 silent" package "$1"; fi; }
    server; bad 1.0.1; touch "$S/full"; run run > /dev/null
    bad 1.0.2; clock 3700
    chk "$kind: it is not taken" "$(run run)|$(said state reason tried package)" "0|rolled_back|${kind}_down|1.0.2|"
    rm "$S/full"; clock 4600; run run > /dev/null; clock 5500
    chk "$kind, room again: the old one runs, and it is said as put back, not as current" "$(run run)|$(said state reason tried package)|$(runs)|$(runs_caddy)" "0|rolled_back|${kind}_once|1.0.2||2.1.0|v2.11.9"
    record="$ST/update.json"
    server; echo 203.0.113.5 > "$S/own_ip"; echo 203.0.113.9 > "$S/peer_ip"; bad 1.0.2; clock 9000
    python3 -I -c 'import json,sys; print(json.dumps({"status":"ok",**{"update_"+k:v for k,v in json.load(open(sys.argv[1])).items()}}))' "$record" > "$S/peer"
    chk "$kind, and so the other server never takes it" "$(run run)|$(said state reason)|$(grep -c restart "$S/systemctl_calls")" "0|waiting|peer_put_back|0"
done
}

# DAY HH:MM of January 2027; the night of the 10th is the first.
at() { export DNS_UPDATE_NOW="$(date -u -d "2027-01-$1 $2:00" +%s)"; }
again() {  # KIND
local kind="$1" new
echo "a program that was put back is tried once more, on a later night"
# `slow` keeps the new one silent while it is being tried: a server too busy to answer.
new() { if [ "$kind" = dns ]; then package "$1" 2.2.0; else CADDY_NEW=2.12.0 package "$1"; fi; }
new=2.2.0; [ "$kind" = caddy ] && new=2.12.0
tries() { grep -c "^restart $([ "$kind" = dns ] && echo scrolldaddy-dns || echo caddy)\$" "$S/systemctl_calls"; }
fresh() { : > "$S/systemctl_calls"; : > "$S/curl_calls"; }
fetched() { grep -c publish_theme "$S/curl_calls"; }
server; new 1.0.1; echo "$new" > "$S/slow"
chk "$kind: the first time" "$(run run)|$(said state reason tried again)|$(runs)|$(runs_caddy)" "0|rolled_back|${kind}_once|1.0.1|2027-01-10T18:15:00Z|2.1.0|v2.11.9"
rm "$S/slow"; fresh; at 10 09:25
chk "$kind: not again that night, nor fetched, though it would serve" "$(run run)|$(tries)|$(fetched)|$(said reason)" "0|0|0|${kind}_once"
at 10 15:00
chk "$kind: nor by hand that day" "$(run now)|$(tries)|$(grep -c 'waiting for a later night' "$S/out")" "1|0|1"
at 11 06:00
chk "$kind: the next night it is, and goes in" "$(run run)|$(said state reason tried again package)|$(runs)|$(runs_caddy)|$(grep -c . "$ST/put_back")" \
    "0|current||||1.0.1|$([ "$kind" = dns ] && echo "2.2.0|v2.11.9" || echo "2.1.0|v2.12.0")|0"

server; new 1.0.1; echo "$new" > "$S/slow"; run run > /dev/null; fresh; at 11 06:00
chk "$kind: it fails again: refused for good" "$(run run)|$(tries)|$(said state reason tried again)|$(runs)|$(runs_caddy)" "0|2|rolled_back|$kind|1.0.1||2.1.0|v2.11.9"
chk "$kind: a power cut in between would have been told from a put-back" "$(cut -d' ' -f2,3 "$S/swapping_at_restart")" "1.0.1 1"
rm "$S/slow"; fresh; at 11 06:20; run run > /dev/null; at 12 06:00
chk "$kind: not tried or fetched on any other night" "$(run run)|$(tries)|$(fetched)|$(said state reason)" "0|0|0|rolled_back|$kind"
new 1.0.2; at 13 06:00
chk "$kind: nor from a later package" "$(run run)|$(tries)|$(said state reason tried again)" "0|0|rolled_back|$kind|1.0.2|"
rm "$ST/put_back"; at 13 07:15
chk "$kind: until somebody deletes the list" "$(run run)|$(said state package)" "0|current|1.0.2"

server; new 1.0.1; echo "$new" > "$S/slow"; run run > /dev/null; rm "$S/slow"
new 1.0.2; at 10 07:20; fresh
chk "$kind: a later package the same night still waits" "$(run run)|$(tries)|$(said reason tried again)" "0|0|${kind}_once|1.0.2|2027-01-10T18:15:00Z"
at 11 06:00
chk "$kind: and brings it the next" "$(run run)|$(said state package)" "0|current|1.0.2"

server; new 1.0.1; echo "$new" > "$S/slow"; run run > /dev/null
echo "$([ "$kind" = dns ] && echo 2.1.0 || echo 2.11.9)" > "$S/slow"
{ cut -d' ' -f1 "$ST/put_back"; echo "1.0.1 0"; } | paste -sd' ' > "$ST/swapping.$kind"
fresh; at 11 06:00; run run > /dev/null; at 11 06:15
chk "$kind: while the previous one does not serve, it is not tried nor fetched" "$(run run)|$(said state reason)|$(fetched)|$(runs)|$(runs_caddy)" "0|rolled_back|${kind}_down|0|2.1.0|v2.11.9"
rm "$S/slow"; at 11 06:30
chk "$kind: and is as soon as that one does" "$(run run)|$(said state package)" "0|current|1.0.1"

server; new 1.0.1; echo "$new" > "$S/slow"; touch "$S/full"; run run > /dev/null
new 1.0.2; at 11 06:00
chk "$kind: still in place, the disk being full, it is not taken from a later package either" "$(run run)|$(said state reason tried package)" "0|rolled_back|${kind}_down|1.0.2|"
}
group_againdns() { again dns; }
group_againcaddy() { again caddy; }

group_againcut() {
local kind how want key
key_of() { if [ "$kind" = dns ]; then cat "$1" "$R/etc/systemd/system/scrolldaddy-dns.service"; else cat "$1"; fi | sha256sum | cut -d' ' -f1; }
echo "the power goes during the second try"
for kind in dns caddy; do
    for how in serves dies; do
        server; mkdir -p "$ST/previous"; cp "$BIN" "$ST/previous/scrolldaddy-dns"; cp "$CADDY" "$ST/previous/caddy"; echo "unit one" > "$ST/previous/scrolldaddy-dns.service"
        if [ "$kind" = dns ]; then dns_program "$BIN" 2.2.0 "$how"; else caddy_program "$CADDY" 2.12.0 "$how"; fi
        key="$(key_of "$([ "$kind" = dns ] && echo "$BIN" || echo "$CADDY")")"
        echo "$key $NOW0" > "$ST/put_back"; echo "$key 1.0.1 1" > "$ST/swapping.$kind"; at 11 06:05
        echo '{"state":"swapping","tried":"1.0.1","again":"2027-01-10T18:15:00Z"}' > "$ST/update.json"
        [ "$how" = serves ] && want="0||0" || want="0|$kind||2"
        chk "$kind, it $how: $([ "$how" = serves ] && echo "it is kept" || echo "that was the second time")" "$(run run)|$([ "$how" = serves ] || said reason again)|$(grep -c "^$key " "$ST/put_back")" "$want"
        chk "  and that program runs" "$(runs)|$(runs_caddy)" "$(case "$kind$how" in dnsserves) echo "2.2.0|v2.11.9" ;; caddyserves) echo "2.1.0|v2.12.0" ;; *) echo "2.1.0|v2.11.9" ;; esac)"
    done
done
for kind in dns caddy; do
    server
    if [ "$kind" = dns ]; then package 1.0.1 2.2.0 dies; else CADDY_NEW="2.12.0 silent" package 1.0.1; fi
    run run > /dev/null; key="$(cut -d' ' -f1 "$ST/put_back")"; echo "$key 1.0.1 1" > "$ST/swapping.$kind"
    at 11 06:05; run run > /dev/null; at 11 06:20; run run > /dev/null
    chk "$kind, before the new one was in place: the old one serving clears nothing, and the second try is the last" \
        "$(said state reason again)|$(grep -c "^$key " "$ST/put_back")|$(runs)|$(runs_caddy)" "rolled_back|$kind||2|2.1.0|v2.11.9"
    : > "$S/systemctl_calls"; at 12 06:00
    chk "  no third" "$(run run)|$(grep -c '^restart' "$S/systemctl_calls")" "0|0"
done
server; mkdir -p "$ST/previous"; cp "$BIN" "$ST/previous/scrolldaddy-dns"; echo "unit one" > "$ST/previous/scrolldaddy-dns.service"
dns_program "$BIN" 2.2.0 dies; echo "aa 1.0.1 1" > "$ST/swapping.dns"; touch "$S/full"; at 11 06:05
chk "the list deleted meanwhile: a first time again, and its put-back is still finished later" "$(run run)|$(said reason)|$(rm "$S/full"; at 11 06:20; run run)|$(grep -c 'is back and serving' "$S/out")|$(runs)|$(grep -c . "$ST/put_back")" "0|dns_down|0|1|2.1.0|1"
}

group_againpeer() {
echo "the other server waits for the second result"
server; package 1.0.1 2.2.0; echo 2.2.0 > "$S/slow"; run run > /dev/null; local one="$ST/update.json"
peer_says() { python3 -I -c 'import json,sys; print(json.dumps({"status":"ok",**{"update_"+k:v for k,v in json.load(open(sys.argv[1])).items()}}))' "$one" > "$S/peer"; }
local r1="$DNS_UPDATE_ROOT" s1="$S"
server; echo 203.0.113.5 > "$S/own_ip"; echo 203.0.113.9 > "$S/peer_ip"; package 1.0.1 2.2.0; local r2="$DNS_UPDATE_ROOT" s2="$S"
peer_says; at 11 05:00; echo 09:00 > "$R/etc/scrolldaddy/reboot_time"
chk "put back once there: not tried here" "$(run run)|$(said reason)|$(runs)" "0|peer_put_back|2.1.0"
export DNS_UPDATE_ROOT="$r1" S="$s1"; rm "$S/slow"; at 11 06:00; run run > /dev/null
export DNS_UPDATE_ROOT="$r2" S="$s2"; peer_says; at 11 06:30
chk "it went in there at the second try: this one still gives it its hour" "$(run run)|$(said reason)|$(runs)" "0|peer_first|2.1.0"
at 11 07:05
chk "and then follows" "$(run run)|$(said state package)|$(runs)" "0|current|1.0.1|2.2.0"
}

group_turn() {
echo "whose turn it is"
server; package 1.0.1 2.2.0; echo 203.0.113.1 > "$S/own_ip"
chk "the lower address waits for the other" "$(run run)|$(said state reason)|$(runs)" "0|waiting|peer_first|2.1.0"
echo '{"status":"ok","update_state":"current","update_package":"1.0.1","update_taken":"2027-01-10T06:10:00Z"}' > "$S/peer"
chk "and an hour more once the other has it" "$(run run)|$(said state reason)|$(runs)" "0|waiting|peer_first|2.1.0"
clock 3400
chk "then follows" "$(run run)|$(said state package)|$(runs)" "0|current|1.0.1|2.2.0"
server; package 1.0.1 2.2.0
echo '{"update_state":"rolled_back","update_tried":"1.0.1","update_package":"1.0.0"}' > "$S/peer"
chk "the other had to put it back: this one does not try" "$(run run)|$(said state reason)|$(runs)" "0|waiting|peer_put_back|2.1.0"
for code in 000 503 403; do
    server; package 1.0.1 2.2.0; echo "$code" > "$S/peer_code"
    chk "the other answers $code: this one is not touched" "$(run run)|$(said state reason)|$(runs)" "0|waiting|peer_down|2.1.0"
done
server; package 1.0.1 2.2.0; touch "$S/peer_leaves"
chk "the other goes away while the cache fills: not touched" "$(run run)|$(said state reason)|$(runs)|$(grep -c restart "$S/systemctl_calls")" "0|waiting|peer_down|2.1.0|0"
server; CADDY_NEW=2.12.0 package 1.0.1 2.2.0
echo '{"update_state":"swapping","update_checked":"2027-01-10T06:14:00Z","update_package":"1.0.0"}' > "$S/peer"
chk "the other is changing a program at this moment: not touched" "$(run run)|$(said state reason)|$(runs)|$(grep -c restart "$S/systemctl_calls")" "0|waiting|peer_swapping|2.1.0|0"
chk "  and this one had said so itself before it looked" "$(grep -o '"state": "[a-z]*", "reason": "[a-z]*"' "$S/record_at_peer_look")" '"state": "swapping", "reason": "dns"'
clock 1000
chk "what a run cut short said a quarter of an hour ago stops nobody" "$(run run)|$(runs)|$(runs_caddy)|$(grep -o '"state": "[a-z]*", "reason": "[a-z]*"' "$S/record_at_peer_look")" '0|2.2.0|v2.12.0|"state": "swapping", "reason": "caddy"'
chk "and the last word is that it is in" "$(said state reason)" "current|"
for bad in http://dns2.example.test -K/etc/passwd; do
    server; package 1.0.1 2.2.0; sed -i "s#^SCD_PEER_URL=.*#SCD_PEER_URL=$bad#" "$R/etc/scrolldaddy/scrolldaddy.env"
    chk "the other's address is $bad: nobody is asked, nothing is touched" "$(run run)|$(said state reason)|$(runs)|$(grep -c -- "$bad" "$S/curl_calls")" "0|waiting|peer_url|2.1.0|0"
done
server; package 1.0.1 2.2.0; echo 10.0.0.9 > "$S/own_ip"
chk "a private address of its own settles nothing" "$(run run)|$(said state reason)" "0|waiting|address"
server; package 1.0.1 2.2.0; sed -i '/PEER/d' "$R/etc/scrolldaddy/scrolldaddy.env"
chk "a server on its own waits for nobody" "$(run run)|$(runs)" "0|2.2.0"
server; package 1.0.1 2.2.0; touch "$S/switched_off"
chk "a service that is switched off is not started" "$(run run)|$(said state reason)|$(grep -c restart "$S/systemctl_calls")" "0|waiting|stopped|0"
}

group_caddy() {
echo "Caddy"
server; CADDY_NEW="2.12.0 badconfig" package 1.0.1 2.2.0
chk "one that refuses this server's configuration is not swapped in; the DNS program stays updated" "$(run run)|$(said state reason)|$(runs)|$(runs_caddy)|$(restarts caddy)" "0|not_ready|caddy_config|2.2.0|v2.11.9|0"
chk "what it said is shown without the token" "$(grep -c 'unknown directive near \*\*\*' "$S/out")|$(grep -c "$TOKEN" "$S/out")" "1|0"
server; CADDY_NEW="2.12.0 nomodule" package 1.0.1
chk "one without the Cloudflare module is not swapped in" "$(run run)|$(said state reason)|$(runs_caddy)" "0|not_ready|caddy_config|v2.11.9"
server; CADDY_NEW="2.12.0 silent" package 1.0.1
chk "one that does not answer goes back" "$(run run)|$(said state reason tried)|$(runs_caddy)|$(cmp -s "$CADDY" "$S/running/caddy" && echo same)" "0|rolled_back|caddy_once|1.0.1|v2.11.9|same"
}

group_setup() {
echo "the power goes in the middle of a swap"
server; package 1.0.1 2.2.0; run run > /dev/null
dns_program "$BIN" 2.3.0; echo "00 1.0.2" > "$ST/swapping.dns"   # in place, never restarted
clock 60; : > "$S/systemctl_calls"
chk "the next look starts the program that is in place, and keeps it when it serves" "$(run run)|$(runs)|$(ls "$ST" | grep -c swapping)" "0|2.3.0|0"
dns_program "$BIN" 2.4.0 dies; echo "11 1.0.4" > "$ST/swapping.dns"; mkdir -p "$ST/previous"; dns_program "$ST/previous/scrolldaddy-dns" 2.3.0; echo "unit one" > "$ST/previous/scrolldaddy-dns.service"
export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 15:00:00" +%s)"
chk "and puts the old one back when it does not, whatever the hour" "$(run run)|$(said state reason tried)|$(runs)" "0|rolled_back|dns_once|1.0.4|2.3.0"
server; package 1.0.1 2.2.0; mkdir -p "$ST"; echo '{"state":"swapping","since":"2027-01-10T06:00:00Z","checked":"2027-01-10T06:00:00Z"}' > "$ST/update.json"
export DNS_UPDATE_NOW="$(date -u -d "2027-01-10 15:00:00" +%s)"
chk "a look that ended before it changed anything is not said to be changing it all day" "$(run run)|$(said state reason since)|$(runs)" "0|waiting|window|2027-01-10T06:00:00Z|2.1.0"

echo "no answer fills the disk"
server; package 1.0.1 2.2.0; run run > /dev/null
chk "whatever curl writes to a file has a limit" "$(grep -- '-o ' "$S/curl_calls" | grep -v -- '-o /dev/null' | grep -vc -- '--max-filesize [0-9]')|$(grep -c '127.0.0.1:8053/health' "$S/curl_calls" | sed 's/^[1-9][0-9]*$/some/')" "0|some"

echo "two looks at once"
server; package 1.0.1 2.2.0; mkdir -p "$ST"
exec 7>>"$ST/lock"; flock 7
chk "the second does nothing" "$(run run)|$(runs)" "0|2.1.0"
flock -u 7; exec 7>&-

echo "a server being set up"
server; rm -rf "${S:?}/running" "$BIN" "$CADDY"; CADDY_NEW=2.12.0 package 1.0.1 2.2.0; touch "$S/switched_off"; echo 000 > "$S/peer_code"; : > "$S/prime_calls"
chk "both programs go in, whatever the other server does" "$(run first)|$(runs)|$(runs_caddy)|$(said state package)" "0|2.2.0|v2.12.0|current|1.0.1"
chk "a list nobody can download is no reason to stop there" "$(grep -c -- '--prime --allow-missing$' "$S/prime_calls")" "1"
chk "a second time is refused while it runs" "$(run first)" "1"

echo "the installer"
server
inst() { bash "$INSTALLER" "$@" > "$S/iout" 2>&1; echo $?; }
chk "on a DNS server the timer is installed" "$(inst --machine /x)|$(ls "$R/etc/systemd/system" | grep -c joinery-dns-update)|$(grep -c 'enable --now joinery-dns-update.timer' "$S/systemctl_calls")" "0|2|1"
chk "it runs the updater beside the installer" "$(grep '^ExecStart=' "$R/etc/systemd/system/joinery-dns-update.service")" "ExecStart=/bin/bash $HERE/dns_server_update.sh run"
: > "$S/systemctl_calls"
chk "a second time changes nothing" "$(inst --machine /x)|$(grep -c '^enable\|daemon-reload' "$S/systemctl_calls")|$(grep -c 'is current' "$S/iout")" "0|0|1"
rm -f "$R/etc/scrolldaddy/scrolldaddy.env"
chk "no DNS server any more: the timer goes" "$(inst --machine /x)|$(ls "$R/etc/systemd/system" | grep -c joinery-dns-update)" "0|0"
chk "any other machine: nothing is done and nothing said" "$(inst --machine /x)|$(wc -c < "$S/iout")" "0|0"
chk "setup is never run by a test" "$(inst setup --reboot-time=09:00)" "1"
}

GROUPS_ALL="hours package prime down swap putback slowback samebad againdns againcaddy againcut againpeer turn caddy setup"
for group in $GROUPS_ALL; do
    mkdir -p "$T/$group"
    ( n=0; "group_$group"; echo "$passed $failed" > "$T/$group/count" ) > "$T/$group/said" 2>&1 &
done
wait
for group in $GROUPS_ALL; do
    cat "$T/$group/said"
    if read -r p f < "$T/$group/count"; then passed=$((passed+p)); failed=$((failed+f))
    else echo "  FAIL: the group $group did not finish"; failed=$((failed+1)); fi
done

echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
