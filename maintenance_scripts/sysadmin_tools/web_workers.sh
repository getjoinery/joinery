#!/usr/bin/env bash
#
# web_workers.sh - is the web tier out of workers? Apache's scoreboard and
# PHP-FPM's pool, as ONE JSON object on stdout.
#
# Version: 1.4 - fpm.slow_requests: how many requests ran past the pool's slow-request time since PHP
#                started, and fpm.slowlog_seconds, that time (0: none set, so nothing is counted)
# Version: 1.3 - apache_modules: the names of the modules Apache loads here, from apache2ctl -M
# Version: 1.2 - fpm.request_terminate_seconds: the [www] pool's request_terminate_timeout, the
#                limit that kills a worker mid-request (specs/ai_recipes_own_request.md)
# Version: 1.1 - a PHP-FPM log that is there and cannot be read counts unknown, never 0 (reviewer2 K6)
# Version: 1.0 - the web_workers observe word of
#                specs/slow_request_diagnosis_words.md WP3. The agent runs this
#                file, verified against the release manifest, with one argument
#                it derives itself (the site's own domain from its config,
#                never a value from the wire) and no stdin.
#
# THE CONTRACT, which tests/integration/web_workers_gate.sh pins:
#
#   - ONE argument: the site's domain, as the agent read it from the site's
#     own config, or nothing on a machine with no site. Anything that is not
#     a host name is treated as nothing.
#   - COUNTS ONLY. Apache's ?auto scoreboard (busy, idle, slots by state) and
#     PHP-FPM's ?json pool status. Never ?full, which lists each worker's
#     request URI and query string; never a request line, never a client.
#   - Both status pages are asked over loopback: the site's own name pinned
#     to 127.0.0.1, https first and then http, where the site vhost answers
#     them for local callers only (default_virtualhost.conf 2.10).
#   - The pool's configured ceiling (pm.max_children) is read from the pool
#     files of the PHP version Apache hands PHP to: the status page does not
#     say it. So is its request_terminate_timeout, in seconds (0 where no
#     file sets one: PHP-FPM's default, no limit), and its
#     request_slowlog_timeout the same way (0: PHP-FPM counts no slow
#     request). Only those three numbers are read; no line of a pool file is
#     sent, and the slow log itself, which holds each slow request's script
#     and stack, is never opened.
#   - How often the ceiling was hit in the last day, counted from PHP-FPM's
#     own log: the history the live status cannot give.
#   - The modules Apache loads, as apache2ctl -M names them with the
#     _module ending dropped: names only, at most 200, on a machine with no
#     site too (a container host's Apache is its proxy). It answers whether
#     a module such as http2 is loaded on this machine.
#   - Every key is ALWAYS present: a source that cannot be read is the string
#     "unknown", a machine with no site "not_reported". Exit 0 whenever the
#     object was printed.
#   - READ ONLY. Any awk: a new server may have mawk alone.

set -u
export LC_ALL=C

CMD_TIMEOUT=10
ROOT="${WEB_WORKERS_ROOT:-}"
LOOPBACK="${WEB_WORKERS_LOOPBACK:-127.0.0.1}"

DOMAIN="${1:-}"
[[ "$DOMAIN" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] || DOMAIN=""

run() { timeout "$CMD_TIMEOUT" "$@" 2>/dev/null; }

# A status page over loopback, https first then http, the site's own name
# pinned so its vhost answers. Prints the body; fails when neither answers 200.
fetch() {  # PATH
    local scheme port body
    for scheme in https http; do
        [[ "$scheme" == https ]] && port=443 || port=80
        body="$(run curl -s -k --max-time 8 --max-filesize 65536 -o - -w '\n%{http_code}' \
            --resolve "${DOMAIN}:${port}:${LOOPBACK}" "${scheme}://${DOMAIN}${1}")" || continue
        [[ "$(tail -n 1 <<< "$body")" == "200" ]] || continue
        head -n -1 <<< "$body"
        return 0
    done
    return 1
}

# The PHP version Apache hands PHP to: conf-enabled's php<ver>-fpm.conf.
active_php() {
    local c
    for c in "${ROOT}"/etc/apache2/conf-enabled/php*-fpm.conf; do
        [[ -e "$c" ]] || continue
        c="$(basename "$c")"
        [[ "$c" =~ ^php([0-9]+\.[0-9]+)-fpm\.conf$ ]] && { printf '%s' "${BASH_REMATCH[1]}"; return 0; }
    done
    return 1
}

emit_apache() {
    local body
    [[ -n "$DOMAIN" ]] || { printf '"not_reported"'; return; }
    body="$(fetch '/server-status?auto')" || { printf '"unknown"'; return; }
    awk -F': ' '
        $1 == "BusyWorkers" && $2 ~ /^[0-9]+$/ { busy = $2 }
        $1 == "IdleWorkers" && $2 ~ /^[0-9]+$/ { idle = $2 }
        $1 == "Scoreboard" { sb = $2 }
        END {
            if (busy == "" || idle == "") { printf "\"unknown\""; exit }
            n = split("_SRWKDCLGI.", keys, "")
            names["_"] = "waiting"; names["S"] = "starting"; names["R"] = "reading"; names["W"] = "writing"
            names["K"] = "keepalive"; names["D"] = "dns"; names["C"] = "closing"; names["L"] = "logging"
            names["G"] = "finishing"; names["I"] = "idle_cleanup"; names["."] = "open_slot"
            for (i = 1; i <= length(sb); i++) { ch = substr(sb, i, 1); if (ch in names) cnt[names[ch]]++ }
            printf "{\"busy\":%d,\"idle\":%d,\"slots\":%d,\"scoreboard\":{", busy, idle, length(sb)
            sep = ""
            for (i = 1; i <= n; i++) { k = names[keys[i]]; printf "%s\"%s\":%d", sep, k, cnt[k] + 0; sep = "," }
            printf "}}"
        }' <<< "$body"
}

# The modules Apache loads: apache2ctl -M prints " http2_module (shared)" a
# line. Names only, sorted, at most 200; "unknown" when it cannot say.
emit_apache_modules() {
    local out
    out="$(run apache2ctl -M)" || { printf '"unknown"'; return; }
    sort <<< "$out" | awk '
        NF == 2 && $1 ~ /^[a-z0-9_]+_module$/ && ($2 == "(static)" || $2 == "(shared)") && n < 200 {
            name = $1; sub(/_module$/, "", name)
            list = list (n++ ? "," : "") "\"" name "\""
        }
        END { if (n) printf "[%s]", list; else printf "\"unknown\"" }'
}

# The pool's pm.max_children as configured, last value wins in file order,
# [www] only. Empty when no file says.
pool_max_children() {
    local ver="$1"
    cat "${ROOT}/etc/php/${ver}/fpm/pool.d/"*.conf 2>/dev/null | awk '
        /^[ \t]*\[/ { sec = $0; gsub(/[ \t\[\]]/, "", sec); next }
        sec == "www" && /^[ \t]*pm\.max_children[ \t]*=/ { v = $0; sub(/.*=[ \t]*/, "", v); gsub(/[^0-9]/, "", v); if (v != "") m = v }
        END { if (m != "") print m }'
}

# The pool's request_terminate_timeout in seconds, last value wins in file
# order, [www] only. PHP-FPM takes a bare number as seconds, or a number with
# s, m, h or d. 0 when no file says (PHP-FPM's default: no limit); empty when
# the value cannot be read.
pool_terminate_seconds() { pool_seconds "$1" request_terminate_timeout; }

# The pool's request_slowlog_timeout in seconds, read the same way: past it
# PHP-FPM counts a request as slow. 0 when no file says: nothing is counted.
pool_slowlog_seconds() { pool_seconds "$1" request_slowlog_timeout; }

pool_seconds() {  # PHP_VERSION DIRECTIVE (one of the two names above, never a caller's)
    local ver="$1"
    cat "${ROOT}/etc/php/${ver}/fpm/pool.d/"*.conf 2>/dev/null | awk -v name="$2" '
        /^[ \t]*\[/ { sec = $0; gsub(/[ \t\[\]]/, "", sec); next }
        sec == "www" { k = $0; sub(/^[ \t]*/, "", k); sub(/[ \t]*=.*/, "", k) }
        sec == "www" && k == name && /=/ { v = $0; sub(/.*=[ \t]*/, "", v); gsub(/[ \t;].*/, "", v); t = v; set = 1 }
        END {
            if (!set) { print 0; exit }
            u = substr(t, length(t)); n = t; mul = 1
            if (u == "s") { n = substr(t, 1, length(t) - 1) }
            else if (u == "m") { n = substr(t, 1, length(t) - 1); mul = 60 }
            else if (u == "h") { n = substr(t, 1, length(t) - 1); mul = 3600 }
            else if (u == "d") { n = substr(t, 1, length(t) - 1); mul = 86400 }
            if (n ~ /^[0-9]+$/) print n * mul
        }'
}

emit_fpm() {
    local body ver max term slow
    [[ -n "$DOMAIN" ]] || { printf '"not_reported"'; return; }
    body="$(fetch '/fpm-status?json')" || { printf '"unknown"'; return; }
    ver="$(active_php)"
    max=""
    term=""
    slow=""
    [[ -n "$ver" ]] && slow="$(pool_slowlog_seconds "$ver")"
    [[ -n "$ver" ]] && max="$(pool_max_children "$ver")"
    [[ -n "$ver" ]] && term="$(pool_terminate_seconds "$ver")"
    # Only the numeric fields, by name; the pool's name reduced to a safe set.
    php -r '
        $d = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($d)) { echo "\"unknown\""; exit; }
        $num = function ($k) use ($d) { return isset($d[$k]) && is_int($d[$k]) ? $d[$k] : null; };
        $out = array(
            "pool"                 => substr(preg_replace("/[^A-Za-z0-9._-]/", "", (string)($d["pool"] ?? "")), 0, 64),
            "process_manager"      => substr(preg_replace("/[^a-z]/", "", (string)($d["process manager"] ?? "")), 0, 16),
            "active"               => $num("active processes"),
            "idle"                 => $num("idle processes"),
            "total"                => $num("total processes"),
            "max_active"           => $num("max active processes"),
            "listen_queue"         => $num("listen queue"),
            "max_listen_queue"     => $num("max listen queue"),
            "max_children_reached" => $num("max children reached"),
            "slow_requests"        => $num("slow requests"),
            "accepted"             => $num("accepted conn"),
            "start_since_seconds"  => $num("start since"),
        );
        $m = $argv[1] ?? "";
        $out["max_children"] = preg_match("/^[0-9]{1,5}$/", $m) ? (int)$m : null;
        $t = $argv[2] ?? "";
        $out["request_terminate_seconds"] = preg_match("/^[0-9]{1,9}$/", $t) ? (int)$t : null;
        $s = $argv[3] ?? "";
        $out["slowlog_seconds"] = preg_match("/^[0-9]{1,9}$/", $s) ? (int)$s : null;
        echo json_encode($out);
    ' -- "$max" "$term" "$slow" <<< "$body" 2>/dev/null || printf '"unknown"'
}

# Lines saying the pool reached its ceiling, in the last 24 hours, from the
# current log and its first rotation.
emit_max_children_events() {
    local ver log since
    ver="$(active_php)" || { printf '"unknown"'; return; }
    log="${ROOT}/var/log/php${ver}-fpm.log"
    [[ -e "$log" || -e "${log}.1" ]] || { printf '0'; return; }
    # A log that is there and cannot be read is not a log with nothing in it.
    { [[ ! -e "$log" || -r "$log" ]] && [[ ! -e "${log}.1" || -r "${log}.1" ]]; } || { printf '"unknown"'; return; }
    # PHP-FPM stamps its log in the machine's local time as [23-Oct-2026
    # 17:08:27]; each stamp becomes YYYYMMDDHHMMSS and is compared as a
    # string, which any awk can do (mawk has no mktime).
    since="$(date -d '24 hours ago' +%Y%m%d%H%M%S)"
    cat "${log}.1" "$log" 2>/dev/null | awk -v since="$since" '
        BEGIN { split("Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec", m, " "); for (i = 1; i <= 12; i++) mon[m[i]] = sprintf("%02d", i) }
        /reached pm\.max_children setting/ {
            if (substr($0, 1, 1) != "[" || substr($0, 22, 1) != "]") next
            d = substr($0, 2, 2); mo = substr($0, 5, 3); y = substr($0, 9, 4); t = substr($0, 14, 8)
            if (!(mo in mon) || d !~ /^[0-9][0-9]$/ || y !~ /^[0-9][0-9][0-9][0-9]$/) next
            gsub(/:/, "", t)
            if (t !~ /^[0-9][0-9][0-9][0-9][0-9][0-9]$/) next
            if ((y mon[mo] d t) >= since) n++
        }
        END { printf "%d", n + 0 }'
}

printf '{"site":"%s","apache":%s,"apache_modules":%s,"fpm":%s,"fpm_max_children_events_24h":%s,"generated_at":%d}\n' \
    "$DOMAIN" "$(emit_apache)" "$(emit_apache_modules)" "$(emit_fpm)" "$(emit_max_children_events)" "$(date +%s)"
exit 0
