#!/bin/bash
# @joinery-test
# name: php_sandbox_words
# tier: safe
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/php_sandbox.sh]
#
# php_sandbox.sh is what the agent's php_sandbox_status and php_sandbox words
# run as root (specs/php_service_sandbox.md WP6). This gate pins its contract
# against a fixture machine: the state read from the files housekeeping
# leaves; reasons cut to plain text; site names of a safe set only; refused
# writes counted per site since PHP started and no log line carried; off
# writes the one switch file, on removes it and the two failure marks; and
# nothing but status, on or off is accepted.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/php_sandbox.sh"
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
jv() { python3 -c 'import json,sys
d=json.loads(sys.argv[1])
for k in sys.argv[2].split("."):
    d=d[int(k)] if isinstance(d,list) else d[k]
print(json.dumps(d) if isinstance(d,(list,dict,bool)) or d is None else d)' "$1" "$2" 2>/dev/null; }
run() { JOINERY_PHP_SANDBOX_ROOT="$R" bash "$SCRIPT" "$@" 2>&1; }

echo "=== The script parses, and takes one word of three ==="
chk "bash -n" "$(bash -n "$SCRIPT" 2>&1 && echo ok)" "ok"
R="$T/m0"; mkdir -p "$R"
for bad in "" "toggle" "status extra" "--help" "off;reboot"; do
    # shellcheck disable=SC2086
    out="$(run $bad)"; rc=$?
    chk "refused: '$bad'" "$rc/$(jv "$out" read)" "2/false"
done
chk "nothing was written by a refused call" "$(find "$R" -mindepth 1 | wc -l)" "0"

echo "=== A machine with no PHP service ==="
out="$(run status)"
chk "state and binding are none" "$(jv "$out" state)/$(jv "$out" binding)/$(jv "$out" refusals)" "none/none/[]"

echo "=== A fenced machine ==="
R="$T/m1"
mkdir -p "$R/etc/php/8.5/fpm/conf.d" "$R/etc/systemd/system/php8.5-fpm.service.d" "$R/var/lib/joinery" \
    "$R/var/www/html/alpha/logs" "$R/var/www/html/beta/logs" "$R/var/www/html/bad name/logs" "$R/var/www/html/nolog"
touch "$R/etc/systemd/system/php8.5-fpm.service.d/joinery-sandbox.conf" "$R/etc/php/8.5/fpm/conf.d/99-joinery-ffi.ini"
date -d '2026-12-20 12:00:00' +%s > "$R/php_started"
{
    echo '[Sun Dec 20 11:00:00.100000 2026] [php:warn] before PHP started: Read-only file system'
    echo '[Sun Dec 20 13:00:00.123456 2026] [php:warn] fopen(/var/www/html/alpha/public_html/x): Read-only file system'
    echo '[Sun Dec 20 13:00:01.500000 2026] [php:warn] something else'
    echo '[Sun Dec 20 14:00:00.500000 2026] [php:warn] SECRET-MARKER "quoted" Read-only file system'
    echo 'a line with no date: Read-only file system'
} > "$R/var/www/html/alpha/logs/error.log"
: > "$R/var/www/html/beta/logs/error.log"
echo '[Sun Dec 20 13:00:00.1 2026] Read-only file system' > "$R/var/www/html/bad name/logs/error.log"
out="$(run status)"
chk "fenced, bound at start-up, no reasons" "$(jv "$out" state)/$(jv "$out" binding)/$(jv "$out" reason)/$(jv "$out" binding_reason)" "fenced/startup//"
chk "refused writes are counted since PHP started, per site with a log, safe names only" "$(jv "$out" refusals)" '[{"site": "alpha", "count": 2, "capped": false}, {"site": "beta", "count": 0, "capped": false}]'
chk "twenty sites or fewer: not capped" "$(jv "$out" refusals_sites_capped)" "false"
# A site the fence is hurting logs thousands of these: one pipeline a log, so
# the word answers well inside its two minutes (review R1).
python3 -c 'import sys
for i in range(12000): print("[Sun Dec 20 13:%02d:%02d.000001 2026] [php:warn] fopen(/x/%d): Read-only file system" % (i//60%60, i%60, i))' > "$R/var/www/html/beta/logs/error.log"
t0=$(date +%s); out="$(run status)"; t1=$(date +%s)
chk "12000 refused writes: the last 5000 counted, and the count says it met the cap" "$(jv "$out" refusals.1.count)/$(jv "$out" refusals.1.capped)" "5000/true"
chk "and it takes seconds, not minutes" "$([ $((t1 - t0)) -le 10 ] && echo quick || echo "slow: $((t1 - t0))s")" "quick"
: > "$R/var/www/html/beta/logs/error.log"
for i in $(seq 1 22); do mkdir -p "$R/var/www/html/s$i/logs"; : > "$R/var/www/html/s$i/logs/error.log"; done
out="$(run status)"
chk "more than twenty sites: twenty counted, and it says so" "$(grep -o '"site"' <<<"$out" | wc -l)/$(jv "$out" refusals_sites_capped)" "20/true"
for i in $(seq 1 22); do rm -rf "${R:?}/var/www/html/s$i"; done
chk "no log line leaves" "$(grep -c 'SECRET-MARKER\|fopen' <<<"$out")" "0"
chk "status writes nothing" "$(jv "$out" converge)/$([ -e "$R/etc/joinery/php-sandbox.off" ] && echo written || echo none)" "null/none"

echo "=== Not fenced: reasons, marks, silent sites ==="
R="$T/m2"
mkdir -p "$R/etc/php/8.5/fpm/conf.d" "$R/var/lib/joinery" "$R/var/www/html/alpha/logs"
echo '[Sun Dec 20 13:00:00.1 2026] Read-only file system' > "$R/var/www/html/alpha/logs/error.log"; date +%s > "$R/php_started"
printf 'sudo still lets the web user run "something" <b>\nsecond line\n' > "$R/var/lib/joinery/php-sandbox.why"
printf 'the site old1 has a sealing class that does not hand off\n' > "$R/var/lib/joinery/php-ffi-preload.why"
printf '0.8.800\nthe site "alpha" did not prove it\nthird\n' > "$R/var/lib/joinery/php-sandbox.failed"
printf '0.8.801\nsealing\n' > "$R/var/lib/joinery/php-ffi-preload.failed"
printf 'beta\nbad name\n../etc\n' > "$R/var/lib/joinery/php-sandbox.silent"
out="$(run status)"
chk "not fenced, with each reason's first line as plain text" "$(jv "$out" state)|$(jv "$out" reason)|$(jv "$out" binding)|$(jv "$out" binding_reason)" \
    "not_fenced|sudo still lets the web user run something b|any_page|the site old1 has a sealing class that does not hand off"
chk "a failed proof's release and reason" "$(jv "$out" failed.release)|$(jv "$out" failed.reason)|$(jv "$out" binding_failed.release)" "0.8.800|the site alpha did not prove it|0.8.801"
chk "silent sites by safe name only" "$(jv "$out" silent)/$(jv "$out" binding_silent)" '["beta"]/[]'
chk "an unfenced machine counts no refusals" "$(jv "$out" refusals)" "[]"
ln -s /etc/hostname "$R/var/lib/joinery/php-sandbox.silent.link"; rm -f "$R/var/lib/joinery/php-sandbox.why"; ln -s /etc/hostname "$R/var/lib/joinery/php-sandbox.why"
chk "a reason file that is a link is not read" "$(jv "$(run status)" reason)" ""
rm -f "$R/var/lib/joinery/php-sandbox.why"

echo "=== off and on ==="
out="$(run off)"; rc=$?
chk "off writes the one switch file and says so" "$rc/$(jv "$out" action)/$(jv "$out" off_switch)/$([ -f "$R/etc/joinery/php-sandbox.off" ] && echo written)" "0/off/true/written"
chk "off leaves the marks" "$([ -f "$R/var/lib/joinery/php-sandbox.failed" ] && echo kept)/$([ -f "$R/var/lib/joinery/php-ffi-preload.failed" ] && echo kept)" "kept/kept"
out="$(run on)"; rc=$?
chk "on removes the switch and both marks" "$rc/$(jv "$out" off_switch)/$(jv "$out" failed)/$(jv "$out" binding_failed)/$(ls "$R/var/lib/joinery" | grep -c failed)" "0/false/null/null/0"
chk "on does not ask a developer box for the fence" "$([ -e "$R/etc/joinery/php-sandbox.on" ] && echo written || echo none)" "none"
chk "the silent list is housekeeping's to clear" "$([ -f "$R/var/lib/joinery/php-sandbox.silent" ] && echo kept)" "kept"

echo "=== The script writes no settings file, and converges through the host runner ==="
chk "no settings file is named for writing" "$(grep -cE '(>|tee|cp|mv|install) .*(joinery-sandbox\.conf|99-joinery-ffi\.ini)' "$SCRIPT")" "0"
chk "the runner is called with housekeeping only, or as a machine" "$(grep -c -- '--only=host_housekeeping.sh' "$SCRIPT")/$(grep -c -- '"${RUNNER}" --machine' "$SCRIPT")" "1/1"

echo
echo "php_sandbox words gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
