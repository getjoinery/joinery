#!/bin/bash
# @joinery-test
# name: web_workers
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/web_workers.sh]
#
# web_workers.sh is what the agent's web_workers observe word runs as root
# (specs/slow_request_diagnosis_words.md WP3). This gate pins its contract:
# with no site it reports apache and fpm as not reported; it asks only the
# site's own name pinned to loopback, never ?full; it reads the scoreboard and
# the pool's numbers and passes nothing else on; it reads the pool's ceiling
# from the active PHP version's pool files, last value winning; it counts the
# ceiling being reached in the last day from PHP-FPM's log, under mawk too;
# and a status page that does not answer is unknown, never zero.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/web_workers.sh"
T=$(mktemp -d)
# The site root the script counts requests under: a stand-in, never this tree's own log.
export WEB_WORKERS_SITE_DIR="$T/site"
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}
jv() {
    php -r '
        $o = json_decode(file_get_contents($argv[1]), true);
        if (!is_array($o)) { echo "NOTJSON"; exit; }
        $v = $o; if ($argv[2] !== "") { foreach (explode(".", $argv[2]) as $k) { if (!is_array($v) || !array_key_exists($k, $v)) { echo "ABSENT"; exit; } $v = $v[$k]; } }
        if ($argv[3] === "keys") { echo is_array($v) ? implode(",", array_keys($v)) : "NOTOBJ"; exit; }
        echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : json_encode($v));
    ' "$1" "$2" "${3:-value}"
}

R="$T/root"
mkdir -p "$R/etc/apache2/conf-enabled" "$R/etc/php/8.3/fpm/pool.d" "$R/etc/php/8.1/fpm/pool.d" "$R/var/log" "$T/bin"
touch "$R/etc/apache2/conf-enabled/php8.3-fpm.conf"
printf '[www]\npm = ondemand\npm.max_children = 5\nrequest_terminate_timeout = 30\n' > "$R/etc/php/8.3/fpm/pool.d/www.conf"
printf '[global]\nprocess_control_timeout = 10s\n[www]\npm.max_children = 9\nrequest_terminate_timeout = 2m ; two minutes\nrequest_slowlog_timeout = 10s\n;request_slowlog_timeout = 99\n[other]\npm.max_children = 40\nrequest_terminate_timeout = 5\nrequest_slowlog_timeout = 1\n' > "$R/etc/php/8.3/fpm/pool.d/zz-joinery-memory.conf"
printf '[www]\npm.max_children = 77\n' > "$R/etc/php/8.1/fpm/pool.d/www.conf"
now=$(date +'%d-%b-%Y %H:%M:%S'); old=$(date -d '30 hours ago' +'%d-%b-%Y %H:%M:%S')
printf '[%s] WARNING: [pool www] server reached pm.max_children setting (5), consider raising it\n' "$old" > "$R/var/log/php8.3-fpm.log.1"
printf '[%s] WARNING: [pool www] server reached pm.max_children setting (5), consider raising it\n[%s] WARNING: [pool www] server reached pm.max_children setting (5), consider raising it\n[%s] NOTICE: fpm is running\n' "$now" "$now" "$now" > "$R/var/log/php8.3-fpm.log"

# A curl that answers as the site vhost's two status pages would, and records
# every URL and --resolve it was asked.
cat > "$T/bin/curl" <<STUB
#!/bin/bash
echo "\$*" >> "$T/curl.log"
url="\${@: -1}"
case "\$url" in
    https://*'/server-status?auto') printf 'ServerVersion: Apache\nBusyWorkers: 7\nIdleWorkers: 0\nScoreboard: WWRRKK_C..\n200' ;;
    https://*'/fpm-status?json') printf '{"pool":"www","process manager":"ondemand","start time":1,"start since":600,"accepted conn":900,"listen queue":4,"max listen queue":12,"listen queue len":0,"idle processes":0,"active processes":9,"total processes":9,"max active processes":9,"max children reached":3,"slow requests":17,"request uri":"/secret?token=LEAK"}\n200' ;;
    *) printf 'nope\n404' ;;
esac
STUB
chmod 755 "$T/bin/curl"

# An apache2ctl that lists modules as the real one does, with one line that is
# not a module name.
cat > "$T/bin/apache2ctl" <<'STUB'
#!/bin/bash
[ "$1" = "-M" ] || exit 1
printf 'Loaded Modules:\n proxy_fcgi_module (shared)\n core_module (static)\n http2_module (shared)\n mpm_event_module (shared)\n evil"name_module (shared)\n'
STUB
chmod 755 "$T/bin/apache2ctl"

echo "=== No site ==="
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" > "$T/none.json" 2>/dev/null; rc=$?
chk "exit 0, every key" "$rc/$(jv "$T/none.json" "" keys)" "0/site,apache,apache_modules,fpm,fpm_max_children_events_24h,requests_24h,generated_at"
chk "no site: apache and fpm not reported, nothing asked" "$(jv "$T/none.json" apache)/$(jv "$T/none.json" fpm)/$(test -e "$T/curl.log" && echo asked || echo none)" "not_reported/not_reported/none"
chk "no site: Apache's modules are still named" "$(jv "$T/none.json" apache_modules)" '["core","http2","mpm_event","proxy_fcgi"]'
chk "a name that is not a host name is no site" "$(PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" 'x.example --resolve evil' 2>/dev/null | php -r '$o=json_decode(stream_get_contents(STDIN),true); echo $o["apache"];')" "not_reported"

echo "=== A site ==="
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/site.json" 2>/dev/null
chk "Apache's busy and idle" "$(jv "$T/site.json" apache.busy)/$(jv "$T/site.json" apache.idle)/$(jv "$T/site.json" apache.slots)" "7/0/10"
chk "the scoreboard by state" "$(jv "$T/site.json" apache.scoreboard.writing)/$(jv "$T/site.json" apache.scoreboard.reading)/$(jv "$T/site.json" apache.scoreboard.keepalive)/$(jv "$T/site.json" apache.scoreboard.open_slot)" "2/2/2/2"
chk "PHP-FPM's pool numbers" "$(jv "$T/site.json" fpm.active)/$(jv "$T/site.json" fpm.listen_queue)/$(jv "$T/site.json" fpm.max_children_reached)/$(jv "$T/site.json" fpm.process_manager)" "9/4/3/ondemand"
chk "the ceiling from the active version's pool files, [www], last file wins" "$(jv "$T/site.json" fpm.max_children)" "9"
chk "the kill timeout from the same files, [www], last file wins, in seconds" "$(jv "$T/site.json" fpm.request_terminate_seconds)" "120"
# Slow requests (web_workers 1.4): the pool's own count, and the time past which it counts one.
chk "slow requests since PHP started, and the slow-request time from [www] alone, a commented line ignored" \
    "$(jv "$T/site.json" fpm.slow_requests)/$(jv "$T/site.json" fpm.slowlog_seconds)" "17/10"
# What every pool says today: no slow-request line at all, so the time is 0 and nothing is counted.
R0="$T/root0"; mkdir -p "$R0/etc/apache2/conf-enabled" "$R0/etc/php/8.3/fpm/pool.d"
: > "$R0/etc/apache2/conf-enabled/php8.3-fpm.conf"
printf '[www]\npm.max_children = 5\n;request_slowlog_timeout = 0\n' > "$R0/etc/php/8.3/fpm/pool.d/www.conf"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R0" bash "$SCRIPT" mysite.example > "$T/site0.json" 2>/dev/null
chk "a pool with no slow-request line: the time is 0, not unknown" "$(jv "$T/site0.json" fpm.slowlog_seconds)/$(jv "$T/site0.json" fpm.request_terminate_seconds)" "0/0"
chk "Apache's modules: names only, sorted, _module dropped, a line that is not a name left out" "$(jv "$T/site.json" apache_modules)" '["core","http2","mpm_event","proxy_fcgi"]'
chk "nothing but the named numbers passes: no request URI" "$(grep -c -E 'LEAK|request uri|secret' "$T/site.json")" "0"
chk "ceiling reached in the last day, from the log and its rotation" "$(jv "$T/site.json" fpm_max_children_events_24h)" "2"
chk "only the site's own name, pinned to loopback" "$(grep -c -v -- '--resolve mysite.example:[0-9]*:127.0.0.1' "$T/curl.log")" "0"
chk "never ?full" "$(grep -c 'full' "$T/curl.log")" "0"

echo "=== Under mawk ==="
ln -s "$(command -v mawk || command -v awk)" "$T/bin/awk"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/mawk.json" 2>/dev/null
chk "the same answer with mawk as awk" "$(jv "$T/mawk.json" apache.busy)/$(jv "$T/mawk.json" fpm.max_children)/$(jv "$T/mawk.json" fpm.request_terminate_seconds)/$(jv "$T/mawk.json" fpm.slowlog_seconds)/$(jv "$T/mawk.json" fpm_max_children_events_24h)/$(jv "$T/mawk.json" apache_modules)" '7/9/120/10/2/["core","http2","mpm_event","proxy_fcgi"]'
rm -f "$T/bin/awk"

if [ "$(id -u)" != 0 ]; then
    chmod 000 "$R/var/log/php8.3-fpm.log"
    PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/unread.json" 2>/dev/null
    chk "a log that is there and cannot be read counts unknown, never 0" "$(jv "$T/unread.json" fpm_max_children_events_24h)" "unknown"
    chmod 644 "$R/var/log/php8.3-fpm.log"
fi

echo "=== Status pages that do not answer ==="
cat > "$T/bin/curl" <<'STUB'
#!/bin/bash
printf 'gone\n503'
STUB
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/down.json" 2>/dev/null; rc=$?
printf '#!/bin/bash\nexit 1\n' > "$T/bin/apache2ctl"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/nomod.json" 2>/dev/null
chk "an apache2ctl that does not answer: modules unknown" "$(jv "$T/nomod.json" apache_modules)" "unknown"
chk "unknown, never zero, still exit 0" "$rc/$(jv "$T/down.json" apache)/$(jv "$T/down.json" fpm)" "0/unknown/unknown"

echo "=== The last day's requests, from the access log (1.5) ==="
# The log is the web user's and its lines hold every visitor's words, so the
# fixture is hostile: quotes, brackets and forged numbers and stamps where a
# visitor can write them (reviewer2's conditions, 2026-12-15).
S="$WEB_WORKERS_SITE_DIR"; mkdir -p "$S/logs"
now="$(LC_ALL=C date -d '1 hour ago' '+%d/%b/%Y:%H:%M:%S %z')"; old="$(LC_ALL=C date -d '30 hours ago' '+%d/%b/%Y:%H:%M:%S %z')"
logline() { printf '203.0.113.7 - - [%s] %s\n' "$1" "$2"; }
{
    logline "$old" '"GET /SECRETold HTTP/1.1" 200 5 40000000 "-" "ua"'
    logline "$old" '"GET /['"$now"'] \"SECRETstamp HTTP/1.1" 200 5 40000000 "-" "ua"'
} > "$S/logs/access.log.1"
{
    logline "$now" '"GET /SECRETa HTTP/1.1" 200 512 500000 "https://ref.example/SECRETref" "ua"'
    logline "$now" '"GET /SECRETb HTTP/1.1" 200 512 2000000 "-" "ua"'
    logline "$now" '"POST /SECRETc HTTP/1.1" 200 512 40000000 "-" "ua"'
    logline "$now" '"GET /\" 200 5 99999999 \"SECRETd HTTP/1.1" 200 5 100 "-" "ua"'
    logline "$now" '"GET / HTTP/1.1" 200 5 100 "-" "SECRETua\" 200 5 99999999 [01/Jan/2099:00:00:00 +0000] \" 200 5 99999999"'
    printf '203.0.113.7 - - [%s] "GET /SECRETlong%s\n' "$now" "$(head -c 1048576 /dev/zero | tr '\0' A)"
    logline "$now" '"GET /SECRETe HTTP/1.1" 200 5 12x4 "-" "ua"'
    logline "$now" '"GET /SECRETf HTTP/1.1" 200 5 "-" "ua"'
    logline "$now" '"GET /SECRETg HTTP/1.1" 200 5 1234567890123 "-" "ua"'
    logline "$now" '"GET /SECRETh HTTP/1.1" 304 - 2000000 "-" "ua"'
    printf '203.0.113.7 - a\\"b\\\\ [%s] "GET /SECRETi HTTP/1.1" 200 5 11000000 "-" "ua"\n' "$now"
    printf 'SECRET a line that is no log line at all\n'
} > "$S/logs/access.log"
want='{"total":11,"untimed":4,"over_1s":4,"over_10s":2,"over_30s":1,"capped":false}'
reqs() { php -r '$o=json_decode(stream_get_contents(STDIN),true); echo json_encode($o["requests_24h"] ?? "missing");' < "$1"; }
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/req.json" 2>/dev/null
chk "counted by stamp and duration: nested limits, old lines out, and nothing a visitor wrote steers a number" "$(reqs "$T/req.json")" "$want"
chk "no byte of any line leaves" "$(grep -c -E 'SECRET|AAAA|203\.0\.113|ref\.example|2099' "$T/req.json")" "0"
ln -s "$(command -v mawk || command -v awk)" "$T/bin/awk"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/reqm.json" 2>/dev/null
chk "the same counts with mawk as awk" "$(reqs "$T/reqm.json")" "$want"
rm -f "$T/bin/awk"
chk "a machine with no site: not reported, the log never opened" "$(PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" 2>/dev/null | php -r '$o=json_decode(stream_get_contents(STDIN),true); echo $o["requests_24h"];')" "not_reported"
# A file larger than the read cap: the newest part only, the half line dropped, and said.
mv "$S/logs" "$S/logs.hostile"; mkdir "$S/logs"
{ logline "$now" '"GET /a HTTP/1.1" 200 5 2000000 "-" "ua"'; logline "$now" '"GET /b HTTP/1.1" 200 5 2000000 "-" "ua"'; logline "$now" '"GET /c HTTP/1.1" 200 5 40000000 "-" "ua"'; } > "$S/logs/access.log"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" WEB_WORKERS_LOG_CAP=120 bash "$SCRIPT" mysite.example > "$T/cap.json" 2>/dev/null
chk "a file over the cap: its newest part, the cut line dropped, capped true" "$(reqs "$T/cap.json")" '{"total":1,"untimed":0,"over_1s":1,"over_10s":1,"over_30s":1,"capped":true}'
{ for i in 1 2 3; do logline "$old" '"GET /z HTTP/1.1" 200 5 2000000 "-" "ua"'; done; logline "$now" '"GET /c HTTP/1.1" 200 5 40000000 "-" "ua"'; } > "$S/logs/access.log"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" WEB_WORKERS_LOG_CAP=240 bash "$SCRIPT" mysite.example > "$T/cap2.json" 2>/dev/null
chk "a cut that left a line older than a day: the whole day was read, so not capped" "$(reqs "$T/cap2.json")" '{"total":1,"untimed":0,"over_1s":1,"over_10s":1,"over_30s":1,"capped":false}'
{ logline "$now" '"GET /a HTTP/1.1" 200 5 2000000 "-" "ua"'; } > "$S/logs/access.log"; cp "$S/logs/access.log" "$S/logs/access.log.1"; : > "$S/logs/access.log.2.gz"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/cap3.json" 2>/dev/null
chk "rotated twice inside a day (both files young, an older rotation there): capped, since part of the day was not read" "$(reqs "$T/cap3.json")" '{"total":2,"untimed":0,"over_1s":2,"over_10s":0,"over_30s":0,"capped":true}'
rm -f "$S/logs/access.log.2.gz"
PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" bash "$SCRIPT" mysite.example > "$T/cap4.json" 2>/dev/null
chk "a log younger than a day with nothing older to read: not capped" "$(reqs "$T/cap4.json")" '{"total":2,"untimed":0,"over_1s":2,"over_10s":0,"over_30s":0,"capped":false}'
rm -f "$S/logs/access.log.1"
# What is not a plain file in a real folder is never opened.
unk() { PATH="$T/bin:$PATH" WEB_WORKERS_ROOT="$R" timeout 20 bash "$SCRIPT" mysite.example 2>/dev/null | php -r '$o=json_decode(stream_get_contents(STDIN),true); echo is_string($o["requests_24h"] ?? null) ? $o["requests_24h"] : "counted";'; }
printf 'root:x:0:0\n' > "$T/elsewhere"; ln -s "$T/elsewhere" "$S/logs/access.log.1"
chk "a log that is a link to another file: unknown, not that file's lines" "$(unk)" "unknown"
rm -f "$S/logs/access.log.1"; mkfifo "$S/logs/access.log.1"
chk "a log that is a pipe: unknown, and no wait on it" "$(unk)" "unknown"
rm -f "$S/logs/access.log.1"
mv "$S/logs" "$S/logs.real"; ln -s "$S/logs.real" "$S/logs"
chk "a logs folder that is a link: unknown" "$(unk)" "unknown"
rm -f "$S/logs"
chk "no logs folder: unknown, never 0" "$(unk)" "unknown"
mkdir "$S/logs"
chk "a logs folder with no access log: unknown, never 0" "$(unk)" "unknown"
mv "$S/logs.real/access.log" "$S/logs/access.log"
if [ "$(id -u)" != 0 ]; then
    chmod 000 "$S/logs/access.log"
    chk "a log that cannot be read: unknown" "$(unk)" "unknown"
    chmod 644 "$S/logs/access.log"
fi
printf '#!/bin/bash\nexit 124\n' > "$T/bin/cat"; chmod 755 "$T/bin/cat"
chk "a read that fails or runs out its time: unknown, never a part count" "$(unk)" "unknown"
rm -f "$T/bin/cat"

echo "=== Static pins ==="
chk "nothing writes" "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -E '\btee\b|>\s*/(etc|var|srv|usr|run)|\brm |\bmv |\bkill\b')" "0"
chk "no gawk-only function" "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -E 'strtonum|mktime|gensub|(^|[^_a-z])match\([^)]*,[^)]*,')" "0"

echo
echo "web_workers gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
