#!/bin/bash
# @joinery-test
# name: site_logs
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/default_virtualhost.conf, public_html/plugins/office_editor/provisioning/install_office_editor.sh, maintenance_scripts/install_tools/_site_supervisor.sh]
#
# Apache writes a site's logs through a process that is the web user
# (default_virtualhost.conf 2.17): logs/ is the web user's folder, and root
# opening a file there by name follows whatever link the name has become. This
# gate runs the template's own writer: alone, fed lines that arrived in parts;
# and in an Apache of its own: what a request leaves in each log, a rotation
# under load, a log that cannot be written, and what is left when Apache stops.
# Becoming the web user takes root, so that half is checked as text here and as
# root on a test box.
#
# Run: bash tests/integration/site_logs_gate.sh
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/install_tools"
T=$(mktemp -d)
stop() { [ -s "$T/pid" ] && kill "$(cat "$T/pid")" 2>/dev/null; for _ in $(seq 50); do [ -e "$T/pid" ] || break; sleep 0.1; done; }
trap 'stop; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
finish() { echo "site_logs gate: $passed passed, $failed failed"; [ "$failed" = 0 ]; exit; }
BECOME='/usr/bin/setpriv --reuid=www-data --regid=www-data --init-groups '

echo "=== no root process opens a log in a site's folder ==="
VHOST="$TOOLS/default_virtualhost.conf"
EDITOR="$ROOT/public_html/plugins/office_editor/provisioning/install_office_editor.sh"
logs() { grep -hE '^[[:space:]]*(ErrorLog|CustomLog|TransferLog)[[:space:]]' "$@"; }
chk "the site's vhost writes six logs" "$(logs "$VHOST" | wc -l)" 6
chk "each through its writer" "$(logs "$VHOST" | grep -vcF 'Log "|${JOINERY_SITE_LOG} /var/www/html/')" 0
chk "which has become the web user" "$(grep -c "^Define JOINERY_SITE_LOG \"${BECOME}/usr/bin/perl -e '" "$VHOST")" 1
chk "in the two formats that begin with its tab" "$(grep -c '^        ErrorLogFormat "\\t\[' "$VHOST")|$(grep -c '^LogFormat "\\t%a .*" joinery_marked$' "$VHOST")|$(logs "$VHOST" | grep -c '" joinery_marked$')" "3|1|3"
# The editor's installer, run as far as the two lines it takes from the template.
SITE_ROOT="$ROOT"
eval "$(sed -n '/^VHOST_TEMPLATE=/,/^fi$/p' "$EDITOR")"
chk "the editor's own host writes the same way" "$(printf '%s' "$EDITOR_LOG" | sed 's/^    //' | paste -sd '|')" \
    "$(grep -m1 -o 'ErrorLogFormat .*' "$VHOST")|ErrorLog \"|\${JOINERY_SITE_LOG} $ROOT/logs/error.log\""
chk "with the same writer" "$LOG_WRITER" "$(grep '^Define JOINERY_SITE_LOG ' "$VHOST")"
# A cron line run as www-data is the web user's own.
appends() { grep -hE '^[^#]*>>[[:space:]]*"?(/var/www/html/[^ ]*/logs/|\$\{?SITE_ROOT\}?/logs/|\$log\b)' "$@" | grep -vc 'www-data php '; }
printf 'echo x >> "/var/www/html/$SITE/logs/error.log"\n    echo "$line" >> "$log"\n' > "$T/old.sh"
chk "a script that appends to a site's log as root would be seen" "$(appends "$T/old.sh")" 2
chk "and there is none" "$(appends "$TOOLS"/*.sh "$ROOT"/maintenance_scripts/sysadmin_tools/*.sh)" 0

echo "=== what the writer makes of lines that arrive in parts ==="
# Apache itself splits the program's arguments; a shell reads this one the same.
WRITER="$(sed -n 's/^Define JOINERY_SITE_LOG "\(.*\)"$/\1/p' "$VHOST")"; WRITER="${WRITER#"$BECOME"}"
writer() { eval "$WRITER \"\$1\""; }
{ printf '\tone\n\tlong '; sleep 0.2; printf '\ttwo\n203.0.113.9 - - planted\n\tthree\n'; } | writer "$T/parts"
chk "a loose part never begins a line; what follows it is whole" "$(paste -sd '|' "$T/parts")" "one|long |two|torn: 203.0.113.9 - - planted|three"
# The machine's Apache jails read these logs: what each would ban for, sent
# once whole and once as a loose part.
if command -v fail2ban-regex > /dev/null && [ -d /etc/fail2ban/filter.d ]; then
    WHEN="$(date -u +'%a %b %d %H:%M:%S.000001 %Y')"; FROM='[pid 1:tid 1] [client 203.0.113.9:1]'
    bannable() {
        case "$1" in
            apache-badbots) echo "203.0.113.9 - - [$(date -u +'%d/%b/%Y:%H:%M:%S +0000')] \"GET / HTTP/1.1\" 200 5 5 \"-\" \"EmailCollector\"" ;;
            apache-auth) echo "[$WHEN] [auth_basic:error] $FROM AH01618: user x not found: /a" ;;
            apache-noscript) echo "[$WHEN] [php:error] $FROM script '/var/www/html/a.php' not found or unable to stat" ;;
            apache-overflows) echo "[$WHEN] [core:error] $FROM AH00126: Invalid URI in request GET /x HTTP/1.1" ;;
        esac
    }
    for jail in apache-badbots apache-auth apache-noscript apache-overflows; do
        for tab in $'\t' ''; do
            { printf '\tone\n'; printf '%s%s\n' "$tab" "$(bannable "$jail")"; } | writer "$T/$jail${tab:+-whole}"
            fail2ban-regex "$T/$jail${tab:+-whole}" "/etc/fail2ban/filter.d/$jail.conf" 2>&1 | grep -oE '[0-9]+ matched' > "$T/$jail${tab:+-whole}.matched" &
        done
    done
    wait $(jobs -p)
    chk "each Apache jail still reads a whole line" "$(cat "$T"/apache-*-whole.matched | sort | uniq -c | tr -s ' ')" " 4 1 matched"
    chk "and never bans an address a loose part names" "$(cat "$T"/apache-{badbots,auth,noscript,overflows}.matched | sort | uniq -c | tr -s ' ')" " 4 0 matched"
else
    echo "  SKIP: fail2ban is not on this machine"
fi
writer "$T/empty" < /dev/null
chk "the file is there from the start, for fail2ban to find" "$([ -f "$T/empty" ] && stat -c %s "$T/empty")" 0
printf 'first\n' > "$T/first"; printf '\tnew\n' | writer "$T/first"
chk "it adds to what is there" "$(paste -sd '|' "$T/first")" "first|new"
mkfifo "$T/fifo"; sleep 30 < "$T/fifo" & READER=$!; START=$SECONDS
seq -f '	%.0f' 200000 | writer "$T/fifo"
chk "a pipe under the log's name holds nothing up" "$([ $((SECONDS - START)) -lt 5 ] && echo yes)" yes
kill "$READER" 2>/dev/null; wait "$READER" 2>/dev/null

MODS=""
for m in mpm_event authz_core authz_host ssl rewrite headers alias dir mime env setenvif filter proxy proxy_fcgi socache_shmcb; do
    MODS+="LoadModule ${m}_module /usr/lib/apache2/modules/mod_${m}.so"$'\n'
done
L="$T/www/st/logs"
mkdir -p "$T/www/st/public_html" "$L" "$T/www/st_test/public_html" "$T/www/st_test/logs"
echo page > "$T/www/st/public_html/serve.php"
up() {
    local try lo; lo=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range); [ "$lo" -gt 3000 ] || lo=10000
    for try in 1 2 3 4 5; do
        P80=$((1024 + RANDOM % (lo - 1100)))
        # As this user, and a log that failed is tried again after one second.
        sed -e "s|{{DOMAIN_NAME}}|s.test|g" -e "s|{{SITE_NAME}}|st|g" -e "s|/var/www/html|$T/www|g" -e "s|/etc/letsencrypt|$T/le|g" \
            -e "s|/etc/ssl/joinery|$T/ph|g" -e "s|$BECOME||" -e 's/=10+time/=1+time/' -e "s|\*:80>|*:$P80>|" "$VHOST" > "$T/site.conf"
        printf 'ServerRoot "%s"\nServerName localhost\nPidFile %s/pid\nErrorLog %s/error.log\nMutex file:%s\n%sTypesConfig /etc/mime.types\nListen 127.0.0.1:%s\n<Location /closed>\nRequire all denied\n</Location>\nInclude %s/site.conf\n' \
            "$T" "$T" "$T" "$T" "$MODS" "$P80" "$T" > "$T/main.conf"
        /usr/sbin/apache2 -f "$T/main.conf" -k start 2> "$T/start.err" || continue
        for _ in $(seq 50); do [ -s "$T/pid" ] && curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$P80/" && return 0; sleep 0.1; done
        stop
    done
    return 1
}
ask() { curl -s -o /dev/null -w '%{http_code}\n' --max-time 15 -H 'Host: s.test' "http://127.0.0.1:$P80/$1"; }
# Until FILE holds WANT lines matching PATTERN, five seconds at most: what it holds.
wait_for() { local n; for _ in $(seq 50); do n=$(cat $3 2>/dev/null | grep -c -- "$1"); [ "$n" -ge "$2" ] && break; sleep 0.1; done; echo "$n"; }

echo "=== what is written ==="
up || { cat "$T/start.err"; chk "Apache starts" no yes; finish; }
ask one > /dev/null
chk "a request is in access.log" "$(wait_for '^127.0.0.1 - - \[.*\] "GET /one HTTP/1.1" [0-9]* [0-9]* [0-9]* "-" "curl/[^"]*"$' 1 "$L/access.log")" 1
: > "$L/error.log"
ask closed > /dev/null
chk "an error of the site's is in error.log, in the form Apache gives it" "$(wait_for '^\[... ... .* 20..\] \[authz_core:error\] \[pid [0-9]*:tid [0-9]*\] \[client 127.0.0.1:[0-9]*\] AH01630: client denied' 1 "$L/error.log")" 1

echo "=== a rotation and a reload under load lose no line ==="
( for i in $(seq 150); do ask "load-$i"; done | sort | uniq -c | tr -s ' ' > "$T/codes" ) & LOAD=$!
sleep 0.3; mv "$L/access.log" "$L/access.log.1"; sleep 0.3; /usr/sbin/apache2 -f "$T/main.conf" -k graceful
wait "$LOAD"
chk "all 150 requests are in the two files" "$(wait_for 'GET /load-' 150 "$L/access.log.1 $L/access.log")" 150
chk "the new file is written" "$([ "$(grep -c 'GET /load-' "$L/access.log")" -gt 0 ] && echo yes)" yes

echo "=== a log that cannot be written never holds the site up ==="
rm -f "$L/access.log"; mkdir "$L/access.log"
pad="$(printf 'x%.0s' $(seq 400))"
chk "300 requests, more than a pipe holds, are all answered" "$(seq 300 | xargs -P8 -I{} curl -s -o /dev/null -w '%{http_code}\n' --max-time 15 -H 'Host: s.test' "http://127.0.0.1:$P80/{}$pad" | grep -vc '^000$')" 300
rmdir "$L/access.log"
for _ in $(seq 30); do ask back > /dev/null; [ -s "$L/access.log" ] && break; sleep 0.1; done
chk "and it is written again once it can be" "$([ -s "$L/access.log" ] && echo yes)" yes

echo "=== nothing is left when Apache stops ==="
stop
for _ in $(seq 50); do pgrep -f "$L/" > /dev/null || break; sleep 0.1; done
chk "no writer outlives it" "$(pgrep -f "$L/" | wc -l)" 0
finish
