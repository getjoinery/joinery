#!/bin/bash
# @joinery-test
# name: slow_upload
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 120
# covers: [maintenance_scripts/install_tools/host_housekeeping.sh, maintenance_scripts/install_tools/default_virtualhost.conf]
#
# A slow upload holds no PHP worker: the joinery-uploads.conf that
# host_housekeeping.sh writes, in a real Apache and PHP-FPM of this gate's own,
# behind the site's own vhost, whose rewrite to serve.php every page goes
# through (a filter that works on a plain address can take itself out there).
#
#   - without the file an upload that trickles in holds a worker, over HTTP/1.1
#     and HTTP/2: the gate can see the fault it is about;
#   - with it none is held, and the upload arrives whole;
#   - an upload over 64 MB, or of no stated length, is refused from outside and
#     taken over loopback, where the document editor saves whole files;
#   - for a site in a container, the Apache of its machine holds the upload and
#     the site is handed it whole;
#   - a form, a raw body, a request with no body and a page work as before;
#   - where waiting uploads have filled the /tmp Apache was given, the next is
#     refused and a page and a form are answered (bwrap makes that /tmp here; on
#     a server the drop-in does, which host_housekeeping_gate.sh reads).
#
# A client from outside is one on 127.0.0.2: only 127.0.0.1 and ::1 are this
# machine to the rule. Nothing of this machine's Apache or PHP is read or changed.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/install_tools"
T=$(mktemp -d)
stop() { [ -s "$T/pid" ] && kill "$(cat "$T/pid")" 2>/dev/null; for _ in $(seq 50); do [ -e "$T/pid" ] || break; sleep 0.1; done; }
trap 'stop; [ -s "$T/fpm.pid" ] && kill "$(cat "$T/fpm.pid")" 2>/dev/null; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
finish() { echo "slow_upload gate: $passed passed, $failed failed"; [ "$failed" = 0 ]; exit; }

echo "=== the file housekeeping writes ==="
H="$T/host"; mkdir -p "$H/etc/apache2/mods-enabled" "$H/etc/apache2/conf-available"
touch "$H/etc/apache2/mods-enabled/mpm_event.load" "$H/etc/apache2/mods-enabled/proxy_fcgi.load"
JOINERY_HOUSEKEEPING_ROOT="$H" bash "$TOOLS/host_housekeeping.sh" > "$T/hk.out" 2>&1
CONF="$H/etc/apache2/conf-enabled/joinery-uploads.conf"
chk "is there and enabled" "$([ -s "$CONF" ] && echo yes)" "yes"
[ -s "$CONF" ] || { tail -5 "$T/hk.out"; finish; }
H2="$T/host2"; mkdir -p "$H2/etc/apache2/mods-enabled" "$H2/etc/apache2/conf-available"
touch "$H2/etc/apache2/mods-enabled/mpm_event.load" "$H2/etc/apache2/mods-enabled/proxy_http.load"
JOINERY_HOUSEKEEPING_ROOT="$H2" bash "$TOOLS/host_housekeeping.sh" > "$T/hk2.out" 2>&1
CONF_HOST="$H2/etc/apache2/conf-enabled/joinery-uploads.conf"
chk "and on a machine whose sites run in containers" "$([ -s "$CONF_HOST" ] && echo yes)" "yes"

W="$T/www/st/public_html"
mkdir -p "$W" "$T/www/st/logs" "$T/www/st_test/public_html" "$T/www/st_test/logs" "$T/le/live/s.test"
cat > "$W/serve.php" <<'EOF'
<?php $f = $_FILES['f']['tmp_name'] ?? ''; $b = $f !== '' ? file_get_contents($f) : file_get_contents('php://input');
echo $_SERVER['REQUEST_METHOD'], ' ', $_GET['__route'] ?? '-', ' ', strlen($b), ' ', md5($b);
EOF
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=s.test \
    -keyout "$T/le/live/s.test/privkey.pem" -out "$T/le/live/s.test/fullchain.pem" 2>/dev/null
cat > "$T/fpm.conf" <<EOF
[global]
error_log = $T/fpm.log
pid = $T/fpm.pid
daemonize = yes
[www]
listen = $T/fpm.sock
pm = static
pm.max_children = 2
pm.status_path = /status
pm.status_listen = $T/status.sock
php_admin_value[post_max_size] = 32M
php_admin_value[upload_max_filesize] = 32M
EOF
FPM="$(ls /usr/sbin/php-fpm[0-9]* 2>/dev/null | tail -1)"
"${FPM:-php-fpm}" -y "$T/fpm.conf" > "$T/fpm.err" 2>&1
chk "PHP-FPM runs" "$([ -S "$T/fpm.sock" ] && echo yes)" "yes"
[ -S "$T/fpm.sock" ] || { cat "$T/fpm.err"; finish; }

MODS=""
for m in mpm_event authz_core authz_host ssl rewrite headers alias dir mime env setenvif filter proxy proxy_fcgi proxy_http socache_shmcb http2 reqtimeout charset_lite; do
    MODS+="LoadModule ${m}_module /usr/lib/apache2/modules/mod_${m}.so"$'\n'
done
WRAP=(env)
up() {  # $1: a file to include, or nothing
    local try lo; lo=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range); [ "$lo" -gt 3000 ] || lo=10000
    for try in 1 2 3 4 5; do
        P80=$((1024 + RANDOM % (lo - 1100))); P443=$((P80 + 1)); PST=$((P80 + 2)); PCH=$((P80 + 3))
        sed -e "s|{{DOMAIN_NAME}}|s.test|g" -e "s|{{SITE_NAME}}|st|g" -e "s|/var/www/html|$T/www|g" \
            -e "s|/etc/letsencrypt|$T/le|g" -e "s|/etc/ssl/joinery|$T/ph|g" \
            -e "s|/usr/bin/setpriv --reuid=www-data --regid=www-data --init-groups ||" \
            -e "s|\*:80>|*:$P80>|" -e "s|\*:443>|*:$P443>|" "$TOOLS/default_virtualhost.conf" > "$T/site.conf"
        cat > "$T/main.conf" <<EOF
ServerRoot "$T"
ServerName localhost
PidFile $T/pid
ErrorLog $T/error.log
Mutex file:$T
${MODS}TypesConfig /etc/mime.types
Protocols h2 http/1.1
Listen 127.0.0.1:$P80
Listen 127.0.0.1:$P443
Listen 127.0.0.1:$PST
Listen 127.0.0.1:$PCH
<FilesMatch "\.ph(?:ar|p|tml)$">
    SetHandler "proxy:unix:$T/fpm.sock|fcgi://localhost"
</FilesMatch>
${1:+Include $1}
<VirtualHost 127.0.0.1:$PST>
    <Location /status>
        SetHandler "proxy:unix:$T/status.sock|fcgi://localhost"
    </Location>
</VirtualHost>
<VirtualHost 127.0.0.1:$PCH>
    ProxyPreserveHost On
    ProxyPass / http://127.0.0.1:$P80/
    RequestHeader set X-Forwarded-Proto "https"
</VirtualHost>
Include $T/site.conf
EOF
        "${WRAP[@]}" /usr/sbin/apache2 -f "$T/main.conf" -k start 2> "$T/start.err" || continue
        for _ in $(seq 50); do [ -s "$T/pid" ] && curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PST/status" && return 0; sleep 0.1; done
        stop
    done
    return 1
}
busy() { curl -s --max-time 3 "http://127.0.0.1:$PST/status" | sed -n 's/^active processes: *//p'; }
send() {
    local to="https://s.test:$P443"; [ -n "${CONTAINER:-}" ] && to="http://s.test:$PCH"
    curl -sk --max-time 30 --interface "${FROM:-127.0.0.2}" "$@" --resolve "s.test:${to##*:}:127.0.0.1" "$to/up/load"
}
code() { send -o "$T/body" -w '%{http_code}' "$@"; }

head -c 90000 /dev/urandom > "$T/small"; SMALL="$(md5sum < "$T/small" | cut -d' ' -f1)"
head -c 20000000 /dev/urandom > "$T/big"; BIG="$(md5sum < "$T/big" | cut -d' ' -f1)"
truncate -s 67108865 "$T/over"

# An upload of 90 KB at 30 KB a second, and how many workers it holds on the way.
slow() {
    send "$1" --limit-rate 30k -T "$T/small" > "$T/slow.out" & local pid=$!
    # Read a second into the upload, counted from when curl is connected.
    for _ in $(seq 100); do ss -Htn state established "( sport = :$P443 or sport = :$PCH )" | grep -q . && break; sleep 0.05; done
    sleep 1; HELD="$(busy)"; wait "$pid"; GOT="$(cat "$T/slow.out")"
}

echo "=== without it ==="
if ! up ""; then chk "Apache runs" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi
for v in --http1.1 --http2; do slow "$v"; chk "$v: a slow upload holds a worker" "$HELD" "1"; done
stop

echo "=== with it ==="
if ! up "$CONF"; then chk "Apache runs with the file" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi
for v in --http1.1 --http2; do
    slow "$v"
    chk "$v: a slow upload holds none" "$HELD" "0"
    chk "$v:   and arrives whole" "$GOT" "PUT up/load 90000 $SMALL"
    chk "$v: a large body arrives whole" "$(send "$v" -T "$T/big")" "PUT up/load 20000000 $BIG"
    chk "$v: so does a form's file" "$(send "$v" -F "f=@$T/big")" "POST up/load 20000000 $BIG"
    chk "$v: a POST with no body is answered" "$(send "$v" -X POST)" "POST up/load 0 d41d8cd98f00b204e9800998ecf8427e"
    chk "$v: a page is answered" "$(send "$v")" "GET up/load 0 d41d8cd98f00b204e9800998ecf8427e"
    chk "$v: one byte over 64 MB is refused" "$(code "$v" -T "$T/over")" "413"
    chk "$v: a body of no stated length is refused" "$(code "$v" -T - < "$T/small")" "411"
done
FROM=127.0.0.1
chk "this machine may send more to itself" "$(send --http1.1 -T "$T/over" | cut -d' ' -f1-3)" "PUT up/load 67108865"
stop
chk "Apache logged no error of its own" "$(grep -cE '\[(core|proxy|proxy_fcgi|charset_lite|http2):(error|crit|alert|emerg)\]' "$T/error.log")" "0"

echo "=== a site in a container, behind its machine's Apache ==="
CONTAINER=1; FROM=127.0.0.2
if ! up ""; then chk "Apache runs" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi
slow --http1.1; chk "without the file a slow upload holds the site's worker" "$HELD" "1"
stop
if ! up "$CONF_HOST"; then chk "Apache runs with the file" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi
slow --http1.1
chk "with it a slow upload holds none" "$HELD" "0"
chk "  and arrives whole" "$GOT" "PUT up/load 90000 $SMALL"
chk "a form's file arrives whole" "$(send -F "f=@$T/big")" "POST up/load 20000000 $BIG"
chk "a page is answered" "$(send)" "GET up/load 0 d41d8cd98f00b204e9800998ecf8427e"
chk "one byte over 64 MB is refused" "$(code -T "$T/over")" "413"
chk "a body of no stated length is refused" "$(code -T - < "$T/small")" "411"
stop
CONTAINER=""

echo "=== when waiting uploads have filled their folder ==="
# 16 MiB of /tmp, and nowhere else Apache can write a waiting upload.
WRAP=(env -u TMPDIR -u TMP -u TEMP bwrap --dev-bind / / --size 16777216 --tmpfs /tmp --ro-bind /var/tmp /var/tmp --bind "$T" "$T")
if ! "${WRAP[@]}" true 2>/dev/null; then echo "  SKIP: bwrap can make no folder of its own here"; finish; fi
FROM=127.0.0.2
if ! up "$CONF"; then chk "Apache runs in it" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi
chk "an upload is taken while there is room" "$(send --http1.1 -T "$T/small")" "PUT up/load 90000 $SMALL"
# One upload that says 60 MB, sends all but 48 KB of the folder's size, and waits.
cat > "$T/hold.py" <<'EOF'
import socket, ssl, sys
c = ssl.create_default_context(); c.check_hostname = False; c.verify_mode = ssl.CERT_NONE
s = c.wrap_socket(socket.create_connection(('127.0.0.1', int(sys.argv[1])), 5, ('127.0.0.2', 0)), server_hostname='s.test')
s.sendall(b'PUT /up/load HTTP/1.1\r\nHost: s.test\r\nContent-Length: 60000000\r\n\r\n')
s.sendall(b'a' * (16777216 - 49152))
print('sent', flush=True)
sys.stdin.read()
EOF
exec 3> >(exec python3 -I "$T/hold.py" "$P443" > "$T/hold.out" 2>&1)
for _ in $(seq 100); do [ -s "$T/hold.out" ] && break; sleep 0.1; done
sleep 0.5
chk "a held upload nearly fills it" "$(cat "$T/hold.out")" "sent"
chk "  and holds no worker" "$(busy)" "0"
chk "the next upload is refused" "$(code --http1.1 -T "$T/small")" "500"
chk "  over HTTP/2 too" "$(code --http2 -T "$T/small")" "500"
chk "a form is answered" "$(send --http1.1 -d "f=1" | cut -d' ' -f1-3)" "POST up/load 3"
chk "a page is answered" "$(send --http1.1)" "GET up/load 0 d41d8cd98f00b204e9800998ecf8427e"
exec 3>&-
for _ in $(seq 50); do GOT="$(send --http1.1 -T "$T/small")"; [ "$GOT" = "PUT up/load 90000 $SMALL" ] && break; sleep 0.1; done
chk "uploads are taken again once the held one has gone" "$GOT" "PUT up/load 90000 $SMALL"
finish
