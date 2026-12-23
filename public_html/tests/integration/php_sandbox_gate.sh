#!/bin/bash
# @joinery-test
# name: php_sandbox_words
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/php_sandbox.sh]
#
# php_sandbox.sh is what the agent's php_sandbox_status word runs as root
# (specs/php_service_sandbox.md WP6). This gate pins its contract against a
# fixture machine: the state read from the files housekeeping leaves; reasons
# cut to plain text; site names of a safe set only; refused writes counted per
# site since PHP started and no log line carried; nothing but status is
# accepted, and it changes nothing on the machine.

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

echo "=== The script parses, and takes the one word ==="
chk "bash -n" "$(bash -n "$SCRIPT" 2>&1 && echo ok)" "ok"
R="$T/m0"; mkdir -p "$R"
for bad in "" "on" "off" "toggle" "status extra" "--help" "off;reboot"; do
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
chk "the off switch reads as not set" "$(jv "$out" off_switch)" "false"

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

echo "=== The off switch is read, and nothing on the machine is changed ==="
mkdir -p "$R/etc/joinery"; touch "$R/etc/joinery/php-sandbox.off"
before="$(find "$R" | sort | md5sum)$(find "$R" -type f -exec md5sum {} + | sort | md5sum)"
out="$(run status)"; rc=$?
chk "a machine that opted out says so" "$rc/$(jv "$out" off_switch)/$(jv "$out" state)" "0/true/not_fenced"
chk "no file is made, changed or removed" "$([ "$before" = "$(find "$R" | sort | md5sum)$(find "$R" -type f -exec md5sum {} + | sort | md5sum)" ] && echo same || echo changed)" "same"
chk "the script runs no housekeeping" "$(grep -cE '_plugin_installers_start|bash +"' "$SCRIPT")" "0"

echo
echo "php_sandbox words gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
