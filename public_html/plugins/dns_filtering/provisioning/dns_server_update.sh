#!/usr/bin/env bash
#
# dns_server_update.sh - a DNS server keeps its two programs, the DNS program
# and its Caddy, at the released version by itself
# (specs/dns_servers_update_themselves.md WP3).
#
# Version: 1.1
#
# Both programs ship in the dns_filtering plugin's signed package. A timer runs
# this every 15 minutes. In the quiet hours before the server's reboot hour it
# asks which package is released, fetches a newer one, has the Joinery agent
# check its signature and the public log, and when either program differs from
# the one running:
#   1. waits its turn: two servers never change on the same night hour, and the
#      second follows only when the first has run the package well for an hour;
#   2. tries the new DNS program beside the running one (--prime fills the
#      cache and checks that it blocks and answers); only then swaps it in;
#   3. checks that it serves, and puts the old one back when it does not, again
#      at every look until the old one serves;
#   4. does the same for Caddy.
# A program that was put back is tried once more on a later night: the server may
# have been too busy to answer, or somebody may have kept it so.
# How it went is written to /var/lib/scrolldaddy-update/update.json, which the
# DNS program passes on in /health: that is how the other server knows whose
# turn it is, and how the management node hears that something is wrong.
#
#   dns_server_update.sh run     the timer's look: in the quiet hours, once an hour
#   dns_server_update.sh now     the same look at once; turn, checks and holds still count
#   dns_server_update.sh first   put the programs on a server being set up
#                                (install_dns_server.sh setup runs it)
#
# To stop it: touch /etc/scrolldaddy/hold_updates. A program that was put back is
# remembered by its hash. Put back twice, it is never tried again; to try it
# again on purpose, or sooner, delete /var/lib/scrolldaddy-update/put_back.
#
# It never touches scrolldaddy.env, dns.json, the Caddyfile, the Cloudflare
# token, the certificates or the logs, and reads nothing from the DNS program's
# own folder: that program could have left a link there.
#
# A test, never root, runs it under DNS_UPDATE_ROOT, which stands in for / in
# every path it keeps, with stand-ins on PATH for curl, systemctl, systemd-run,
# runuser, getent, ip and joinery-agent; DNS_UPDATE_NOW is its clock.

set -uo pipefail
export LC_ALL=C
# What this keeps is root's alone, the lock above all: whoever can read a file
# can lock it. The one file for others, update.json, says so itself.
umask 077

CMD="${1:-}"
TROOT=""
if [ "$(id -u)" -ne 0 ] && [ -n "${DNS_UPDATE_ROOT:-}" ]; then
    TROOT="${DNS_UPDATE_ROOT%/}"
else
    PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
    export PATH
fi

SERVER="${UPGRADE_SERVER:-https://getjoinery.com}"
SERVER="${SERVER%/}"
PLUGIN=dns_filtering
ETC="${TROOT}/etc/scrolldaddy"
ENV_FILE="${ETC}/scrolldaddy.env"
HOLD="${ETC}/hold_updates"
REBOOT_TIME_FILE="${ETC}/reboot_time"
CADDYFILE="${TROOT}/etc/caddy/Caddyfile"

DNS_UNIT=scrolldaddy-dns
DNS_BIN="${TROOT}/usr/local/bin/scrolldaddy-dns"
DNS_UNIT_FILE="${TROOT}/etc/systemd/system/scrolldaddy-dns.service"
DNS_USER=scrolldaddy
CADDY_UNIT=caddy
CADDY_BIN="${TROOT}/usr/bin/caddy"
CADDY_USER=caddy

# Root's own folder. Only update.json in it is for anyone else to read.
STATE="${TROOT}/var/lib/scrolldaddy-update"
RECORD="${STATE}/update.json"
ASKED="${STATE}/asked"          # when the release server last answered, and what it said
RETRY="${STATE}/retry_after"    # a package that was not ready is not tried again before this
PUT_BACK="${STATE}/put_back"    # a line for each time a program was put back: its hash, and when
SWAPPING="${STATE}/swapping"    # .dns, .caddy: a swap, or a put-back, that is not finished:
                                # its hash, the package, and how often it had been put back before
PREVIOUS="${STATE}/previous"
PACKAGE="${STATE}/package"
# Where the package's own list says its files are; the agent holds it to that.
PKG="${PACKAGE}/public_html/plugins/${PLUGIN}"

HOUR=3600
LATER=$(( 12 * HOUR ))          # more than the quiet hours of one night, less than the time to the next
UNPACKED_MAX="${TROOT:+${DNS_UPDATE_UNPACKED_MAX:-}}"; UNPACKED_MAX="${UNPACKED_MAX:-400000000}"   # bytes; several times what a package is
POLL="${TROOT:+${DNS_UPDATE_POLL:-}}"; POLL="${POLL:-1}"
WAIT="${TROOT:+${DNS_UPDATE_WAIT:-}}"    # a test does not wait half a minute for what never comes
KEEP="${TROOT:+6}"; KEEP="${KEEP:-20}"   # the looks in a row, a second apart, a program just put in must pass

say() { echo "dns server update: $*"; }

case "$CMD" in run|now|first) ;; *)
    echo "usage: dns_server_update.sh run|now|first" >&2; exit 2 ;;
esac
if [ "$(id -u)" -ne 0 ] && [ -z "$TROOT" ]; then
    echo "dns server update: run as root" >&2; exit 1
fi
if [ ! -f "$ENV_FILE" ]; then
    say "this machine is not a DNS server (no ${ENV_FILE#"$TROOT"})"
    exit 0
fi
if [ "$CMD" = first ] && systemctl is-active --quiet "$DNS_UNIT"; then
    say "the DNS service already runs here; use: dns_server_update.sh now"
    exit 1
fi

now() { if [ -n "$TROOT" ] && [ -n "${DNS_UPDATE_NOW:-}" ]; then echo "$DNS_UPDATE_NOW"; else date +%s; fi; }
version_ok() { [[ "$1" =~ ^[0-9]{1,4}\.[0-9]{1,5}\.[0-9]{1,6}$ ]]; }
# True when $1 is a lower version than $2.
older() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n 1)" = "$1" ]; }
hash_of() { sha256sum < "$1" 2> /dev/null | cut -d' ' -f1; }

# One value of a JSON object in a file: text or a number as it is, anything
# else (absent, a list, not JSON) as nothing.
json_get() {  # FILE KEY
    python3 -I -c '
import json, sys
try:
    with open(sys.argv[1], encoding="utf-8") as f:
        v = json.load(f).get(sys.argv[2])
except (OSError, ValueError, AttributeError):
    v = None
if isinstance(v, (str, int)) and not isinstance(v, bool):
    print(str(v).replace("\n", " ")[:300])
' "$1" "$2"
}

# A time in a record or an answer, in seconds; nothing when it is not one.
time_of() {  # FILE KEY
    local at; at="$(json_get "$1" "$2")"
    [[ "$at" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] && date -u -d "$at" +%s 2> /dev/null
}

# A setting of the DNS service, read as systemd reads the file and never sourced.
env_value() {  # NAME
    sed -n "s/^$1=//p" "$ENV_FILE" | tail -n 1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}

# --- what was put back -----------------------------------------------------------------
put_backs() {  # KEY: how often
    local times=0
    [ -z "$1" ] || times="$(grep -c "^$1 " "$PUT_BACK" 2> /dev/null)"
    echo "${times:-0}"
}
again_at() {  # KEY: from when it is tried once more, in seconds; nothing when it is not
    local at
    [ "$(put_backs "$1")" = 1 ] || return 0
    at="$(sed -n "s/^$1 \([0-9]\{1,11\}\)$/\1/p" "$PUT_BACK")"
    [ -z "$at" ] || echo $(( at + LATER ))
}
# The swap of KIND ended in a put-back that is not finished: it was put back more
# often than when that swap began.
going_back() {  # KIND
    local key="" times=""
    [ -f "${SWAPPING}.$1" ] && read -r key _ times < "${SWAPPING}.$1"
    [ "$(put_backs "$key")" -gt "${times:-0}" ]
}
# Not to be tried now. One whose previous program is not serving yet waits for
# that as well: until then nothing says which of the two is at fault.
barred() {  # KIND KEY
    local at
    [ "$(put_backs "$2")" -gt 0 ] || return 1
    going_back "$1" && return 0
    at="$(again_at "$2")"
    [ -z "$at" ] || [ "$(now)" -lt "$at" ]
}
# The program in place, named as a mark names it.
in_place() {  # KIND
    if [ "$1" = dns ]; then cat "$DNS_BIN" "$DNS_UNIT_FILE" | sha256sum | cut -d' ' -f1; else hash_of "$CADDY_BIN"; fi
}
# It served: nothing is held against it any more.
cleared() { [ ! -f "$PUT_BACK" ] || sed -i "/^$1 /d" "$PUT_BACK"; }  # KEY
put_back_reason() {  # KIND KEY
    if [ -n "$(again_at "$2")" ]; then echo "${1}_once"; else echo "$1"; fi
}

# --- the record ----------------------------------------------------------------------
# What this server took last and when, what it tried and put back and from when
# that is tried once more (`again`), and how the last look went. `since` is when
# the present state began; the states of being behind (waiting, not_ready,
# cannot_look, and swapping, which lasts seconds) are one state for that, so a
# server that waits one hour and cannot look the next still counts its days.
install -d -m 755 "$STATE" || { echo "dns server update: ${STATE} could not be made" >&2; exit 1; }
TAKEN="$(json_get "$RECORD" package)"
TAKEN_AT="$(json_get "$RECORD" taken)"
TRIED="$(json_get "$RECORD" tried)"
AGAIN="$(time_of "$RECORD" again)"
version_ok "$TAKEN" || TAKEN=""
version_ok "$TRIED" || TRIED=""
# A server being set up has nothing yet, whatever an earlier life left here.
[ "$CMD" != first ] || { TAKEN=""; TAKEN_AT=""; TRIED=""; AGAIN=""; rm -f "${SWAPPING}.dns" "${SWAPPING}.caddy"; }

# The program, dns or caddy, whose previous one was put back and has not served
# since. Nothing when there is none.
down_now() {
    local kind
    for kind in dns caddy; do
        going_back "$kind" && { echo "$kind"; return; }
    done
}

record() {  # STATE REASON; a program that is down is said before anything else
    local caddy="" down
    down="$(down_now)"
    [ -z "$down" ] || set -- rolled_back "${down}_down"
    [ -x "$CADDY_BIN" ] && caddy="$("$CADDY_BIN" version 2> /dev/null | head -n 1 | cut -d' ' -f1)"
    python3 -I - "$RECORD" "$(now)" "$1" "$2" "$TAKEN" "$TAKEN_AT" "$TRIED" "$AGAIN" "${caddy#v}" <<'PY' || say "WARNING - the record could not be written"
import json, os, sys, time
path, at, state, reason, package, taken, tried, again, caddy = sys.argv[1:10]
def told(seconds):
    return time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(int(seconds)))
now = told(at)
try:
    with open(path, encoding='utf-8') as f:
        old = json.load(f)
    old = old if isinstance(old, dict) else {}
except (OSError, ValueError):
    old = {}
behind = ('waiting', 'not_ready', 'cannot_look', 'swapping')
was = old.get('state')
same = (was in behind and state in behind) or (
    was == state and old.get('package') == package and old.get('tried', '') == tried)
since = old.get('since') if same and isinstance(old.get('since'), str) else now
new = {'state': state, 'reason': reason, 'since': since, 'checked': now,
       'package': package, 'taken': taken, 'tried': tried,
       'again': told(again) if again else '', 'caddy': caddy}
tmp = path + '.new'
with open(tmp, 'w', encoding='utf-8') as f:
    json.dump({k: v for k, v in new.items() if v != ''}, f)
    f.write('\n')
    f.flush()
    os.fsync(f.fileno())
os.chmod(tmp, 0o644)
os.replace(tmp, path)
PY
}

# Every look ends here. The timer's run is no failure of the unit whatever the
# state: the record carries it. Somebody at a terminal gets a non-zero exit.
finish() {  # STATE REASON WORDS
    local down
    record "$1" "$2"
    say "$3"
    down="$(down_now)"
    [ -z "$down" ] || say "WARNING - the ${down} program does not serve here; putting the previous one back is tried again at every look, unless updates are held"
    if [ "$CMD" = run ] || { [ "$1" = current ] && [ -z "$down" ]; }; then exit 0; fi
    exit 1
}
take() {  # the package is what this server runs now
    TAKEN="$WANTED"; TAKEN_AT="$(date -u -d "@$(now)" +%Y-%m-%dT%H:%M:%SZ)"
    [ -n "$(down_now)" ] || { TRIED=""; AGAIN=""; }
    rm -f "$RETRY"
    rm -rf "${PACKAGE:?}"
    finish current "" "$1"
}
not_ready() {  # REASON WORDS
    echo $(( $(now) + HOUR )) > "$RETRY"
    finish not_ready "$1" "$2; nothing was changed, and it is tried again in an hour"
}
refuse() {  # REASON WORDS
    rm -rf "${PACKAGE:?}"
    finish refused "$1" "$2"
}

exec 9> "${STATE}/lock"
flock -n 9 || { say "another look is under way"; exit 0; }
WORK="$(mktemp -d "${STATE}/work.XXXXXX")" || { echo "dns server update: no working folder" >&2; exit 1; }
trap 'rm -rf "${WORK:?}" "${DNS_BIN}.new" "${CADDY_BIN}.new" "${DNS_UNIT_FILE}.new"' EXIT
# What a run cut short left behind; the lock says none is running.
find "$STATE" -mindepth 1 -maxdepth 1 -name 'work.*' ! -path "$WORK" -exec rm -rf {} +

# --- does it serve? --------------------------------------------------------------------
PORT="$(env_value SCD_DOH_PORT)"
[[ "$PORT" =~ ^[0-9]{1,5}$ ]] || PORT=8053

# The HTTP code of a whole answer, 000 for any other: curl says 200 also of one
# it cut off, because it went on too long or never ended.
http_code() {  # CURL'S ARGUMENTS
    local code
    if code="$(curl -s -w '%{http_code}' "$@" 2> /dev/null)"; then echo "$code"; else echo 000; fi
}
local_health() {  # into $WORK/health; prints the HTTP code
    http_code --max-time 4 --max-filesize 1000000 -o "${WORK}/health" "http://127.0.0.1:${PORT}/health"
}

# Both checks below are told whose turn it is to prove itself. An `old` program
# passes with a few looks in a row. A `new` one, just put in, is watched for
# twenty seconds while it serves, and fails the moment it has died: its service
# would start it again and again, and every second of that is a server down.
# Either has so long to begin answering, and then has to go on.

# The DNS program is up, has not restarted by itself, and answers 200 (503 is
# answering unfiltered), as VERSION when one is given.
dns_serves() {  # new|old [VERSION]
    local good=0 need=3 deadline=$(( SECONDS + ${WAIT:-30} ))
    [ "$1" = new ] && need="$KEEP"
    while :; do
        if ! systemctl is-active --quiet "$DNS_UNIT" || [ "$(systemctl show "$DNS_UNIT" -p NRestarts --value 2> /dev/null)" != 0 ]; then
            [ "$1" = new ] && return 1
            good=0
        elif [ "$(local_health)" = 200 ] && { [ -z "${2:-}" ] || [ "$(json_get "${WORK}/health" version)" = "$2" ]; }; then
            good=$(( good + 1 ))
            [ "$good" -ge "$need" ] && return 0
        else
            good=0
        fi
        [ "$good" = 0 ] && [ "$SECONDS" -gt "$deadline" ] && return 1
        sleep "$POLL"
    done
}

# The name members reach this server by: the first site address after the
# installer's mark in the Caddyfile. Both servers answer it.
public_name() {
    sed -n '/^# scrolldaddy-dns/,$p' "$CADDYFILE" 2> /dev/null \
        | sed -n 's/^\([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]\{2,\}\) *{.*$/\1/p' | head -n 1
}
caddy_serves() {  # new|old [SECONDS_TO_WAIT]
    local name good=0 need=2 deadline=$(( SECONDS + ${WAIT:-${2:-20}} ))
    [ "$1" = new ] && need="$KEEP"
    name="$(public_name)"
    [ -n "$name" ] || return 1
    while :; do
        if [ "$1" = new ] && ! systemctl is-active --quiet "$CADDY_UNIT"; then
            return 1
        elif [ "$(http_code --max-time 4 -o /dev/null --resolve "${name}:443:127.0.0.1" "https://${name}/health")" = 200 ]; then
            good=$(( good + 1 ))
            [ "$good" -ge "$need" ] && return 0
        else
            good=0
        fi
        [ "$good" = 0 ] && [ "$SECONDS" -gt "$deadline" ] && return 1
        sleep "$POLL"
    done
}

# --- swapping, and putting back -----------------------------------------------------------
# Always by rename, so a whole program is there whatever happens in between.
put_in() {  # FROM TO MODE
    install -m "$3" "$1" "${2}.new" && sync -f "${2}.new" && mv -f "${2}.new" "$2"
}
restart_dns() {
    systemctl daemon-reload
    systemctl reset-failed "$DNS_UNIT" > /dev/null 2>&1 || true
    systemctl restart "$DNS_UNIT"
}
# True when the previous program is in place again, whole, and serves. A copy
# that failed (a full disk) leaves the new one there: that is never enough,
# however well it does for a moment.
back_out_dns() {
    local back=0
    say "putting the previous DNS program back"
    put_in "${PREVIOUS}/scrolldaddy-dns" "$DNS_BIN" 755 && put_in "${PREVIOUS}/scrolldaddy-dns.service" "$DNS_UNIT_FILE" 644 && back=1
    restart_dns
    [ "$back" = 1 ] && dns_serves old
}
back_out_caddy() {
    local back=0
    say "putting the previous Caddy back"
    put_in "${PREVIOUS}/caddy" "$CADDY_BIN" 755 && back=1
    systemctl restart "$CADDY_UNIT"
    [ "$back" = 1 ] && caddy_serves old
}
# It is there already and serves by now: nothing to restart.
is_back() {  # KIND
    if [ "$1" = dns ]; then
        cmp -s "${PREVIOUS}/scrolldaddy-dns" "$DNS_BIN" && cmp -s "${PREVIOUS}/scrolldaddy-dns.service" "$DNS_UNIT_FILE" && dns_serves old
    else
        cmp -s "${PREVIOUS}/caddy" "$CADDY_BIN" && caddy_serves old
    fi
}
# The package is worth another look as soon as one program in it is.
again_with() {  # KEY
    local at; at="$(again_at "$1")"
    if [ -n "$at" ] && { [ -z "$AGAIN" ] || [ "$at" -lt "$AGAIN" ]; }; then AGAIN="$at"; fi
}
rolled_back() {  # KIND KEY: put KIND back and say so
    local next="it was the second time, so it is not tried again"
    echo "$2 $(now)" >> "$PUT_BACK"
    TRIED="$WANTED"
    again_with "$2"
    [ -z "$(again_at "$2")" ] || next="it is tried once more on a later night"
    if "back_out_$1"; then
        rm -f "${SWAPPING}.$1"
        finish rolled_back "$(put_back_reason "$1" "$2")" "the new $1 program of package ${WANTED} did not serve; the previous one is back and serving; ${next}"
    fi
    # The mark stays, so the next look goes on with it.
    finish rolled_back "$1_down" "the new $1 program of package ${WANTED} did not serve, and the previous one could not be put back or does not serve either"
}

# Two things are settled before anything else, whatever the hour.
# - A run was cut short in the middle of a swap (the power, a kill). Whichever
#   program is in place is started afresh, since the one running may be the one
#   it replaced, and either serves or goes back.
# - The previous program was put back and did not serve: the disk was full, or it
#   was slow to start. It is tried again until it serves. The look goes on when
#   it does not: a newer package may be what helps. Updates held since, or the
#   service switched off, mean that somebody is at work here: then it is only
#   looked at.
[ ! -f "${SWAPPING}.dns" ] && [ ! -f "${SWAPPING}.caddy" ] || AGAIN=""
for kind in dns caddy; do
    [ -f "${SWAPPING}.${kind}" ] || continue
    key=""; WANTED=""; times=""
    read -r key WANTED times < "${SWAPPING}.${kind}"
    if going_back "$kind"; then
        TRIED="${TRIED:-$WANTED}"
        again_with "$key"
        if is_back "$kind" || { [ ! -e "$HOLD" ] && systemctl is-enabled --quiet "$DNS_UNIT" 2> /dev/null && "back_out_${kind}"; }; then
            rm -f "${SWAPPING}.${kind}"
            say "the previous ${kind} program is back and serving"
        else
            say "the previous ${kind} program is not back or does not serve"
        fi
        record rolled_back "$(put_back_reason "$kind" "$key")"
        continue
    fi
    say "the last run was cut short while it swapped the ${kind} program"
    # Somebody deleted put_back since: this is a first try again.
    [ "$(put_backs "$key")" -ge "${times:-0}" ] || echo "${key} ${WANTED} 0" > "${SWAPPING}.${kind}"
    if { [ "$kind" = dns ] && restart_dns && dns_serves new; } \
            || { [ "$kind" = caddy ] && systemctl restart "$CADDY_UNIT" && caddy_serves new; }; then
        say "it serves"
        # Cut short before the new one was in place, it is the old one that serves.
        if [ "$(in_place "$kind")" = "$key" ]; then cleared "$key"; else again_with "$key"; fi
    elif [ -f "${PREVIOUS}/$([ "$kind" = dns ] && echo scrolldaddy-dns || echo caddy)" ]; then
        rolled_back "$kind" "$key"
    fi
    rm -f "${SWAPPING}.${kind}"
done

# --- held, or not the hour? -------------------------------------------------------------
if [ -e "$HOLD" ] && [ "$CMD" != first ]; then
    finish held held "updates are held (${HOLD#"$TROOT"})"
fi

# The four hours before this server's reboot hour (UTC), less the last half
# hour, so that a reboot never lands in the middle of a swap. No hour set: any
# time.
quiet_hours() {
    local at before
    at="$(head -n 1 "$REBOOT_TIME_FILE" 2> /dev/null)"
    [[ "$at" =~ ^([01][0-9]|2[0-3]):([0-5][0-9])$ ]] || return 0
    before=$(( (10#${BASH_REMATCH[1]} * 60 + 10#${BASH_REMATCH[2]}) - ($(now) / 60 % 1440) ))
    [ "$before" -lt 0 ] && before=$(( before + 1440 ))
    [ "$before" -ge 30 ] && [ "$before" -le 240 ]
}
if [ "$CMD" = run ] && ! quiet_hours; then
    # A hold that was lifted, or a swap that is over, is not said for another day.
    case "$(json_get "$RECORD" state)" in held|swapping) record waiting window ;; esac
    exit 0
fi

# --- is there something newer? --------------------------------------------------------------
WANTED=""
if [ "$CMD" = run ] && read -r at said 2> /dev/null < "$ASKED" && [[ "$at" =~ ^[0-9]+$ ]] && version_ok "$said" \
        && [ "$at" -le "$(now)" ] && [ $(( $(now) - at )) -lt "$HOUR" ]; then
    WANTED="$said"
fi
if [ -z "$WANTED" ]; then
    if curl -sS --proto '=https' --max-time 60 --max-filesize 8000000 -o "${WORK}/release" "${SERVER}/utils/upgrade?serve-upgrade=1" 2> "${WORK}/err"; then
        WANTED="$(python3 -I -c '
import json, sys
try:
    with open(sys.argv[1], encoding="utf-8") as f:
        plugins = json.load(f).get("published_plugins")
    print(next(str(p.get("version", "")) for p in plugins if isinstance(p, dict) and p.get("name") == sys.argv[2]))
except (OSError, ValueError, AttributeError, TypeError, StopIteration):
    pass
' "${WORK}/release" "$PLUGIN")"
    fi
    version_ok "$WANTED" || finish cannot_look server "${SERVER} did not say which ${PLUGIN} package is released"
    echo "$(now) ${WANTED}" > "$ASKED"
fi
if [ "$WANTED" = "$TAKEN" ]; then
    rm -rf "${PACKAGE:?}"
    finish current "" "package ${WANTED} is what this server runs"
fi
if [ -n "$TAKEN" ] && older "$WANTED" "$TAKEN"; then
    refuse older "${SERVER} says ${WANTED} is released, older than ${TAKEN} here; an older package is never put back"
fi
if [ "$WANTED" = "$TRIED" ] && [ -s "$PUT_BACK" ] && [ "$(json_get "$RECORD" state)" = rolled_back ] \
        && { [ -n "$(down_now)" ] || [ -z "$AGAIN" ] || [ "$(now)" -lt "$AGAIN" ]; }; then
    finish rolled_back "$(json_get "$RECORD" reason)" "package ${WANTED} was put back here; waiting for $([ -z "$AGAIN" ] || echo "a later night, or ")a newer one"
fi
if [ "$CMD" = run ] && at="$(head -n 1 "$RETRY" 2> /dev/null)" && [[ "$at" =~ ^[0-9]+$ ]] && [ "$(now)" -lt "$at" ]; then
    exit 0
fi

# --- fetch it, and have the agent check it ------------------------------------------------------
package_version() { json_get "${PKG}/plugin.json" version; }
if [ ! -d "$PKG" ] || [ "$(package_version)" != "$WANTED" ]; then
    rm -rf "${PACKAGE:?}"
    say "fetching package ${WANTED}"
    curl -sSfL --proto '=https' --proto-redir '=https' --max-time 900 --max-filesize 200000000 -o "${WORK}/package.tar.gz" \
        "${SERVER}/utils/publish_theme?download=${PLUGIN}&type=plugin" \
        || finish cannot_look download "package ${WANTED} could not be downloaded from ${SERVER}"
    mkdir "${WORK}/x"
    # Nobody has checked these bytes yet, and a small file can unpack to one that
    # fills the disk: counted before a byte is written, and once more after, for
    # files with holes, which take no room but are read in full.
    [ "$(gzip -dc "${WORK}/package.tar.gz" 2> /dev/null | head -c $(( UNPACKED_MAX + 1 )) | wc -c)" -le "$UNPACKED_MAX" ] \
        || refuse size "package ${WANTED} unpacks to more than $(( UNPACKED_MAX / 1000000 )) MB, which no package of ours does"
    tar -C "${WORK}/x" -xzf "${WORK}/package.tar.gz" --no-same-owner --no-same-permissions "$PLUGIN" 2> /dev/null \
        || finish cannot_look download "what ${SERVER} sent for package ${WANTED} does not unpack"
    rm -f "${WORK}/package.tar.gz"
    [ "$(du -sb "${WORK}/x" | cut -f1)" -le "$UNPACKED_MAX" ] \
        || refuse size "package ${WANTED} holds more than $(( UNPACKED_MAX / 1000000 )) MB, which no package of ours does"
    [ -z "$(find "${WORK}/x" ! -type f ! -type d | head -n 1)" ] \
        || refuse signature "package ${WANTED} holds something that is not a file"
    mkdir -p "$(dirname "$PKG")" && mv "${WORK}/x/${PLUGIN}" "$PKG" \
        || finish cannot_look download "package ${WANTED} could not be put in ${PACKAGE}"
fi
# Asked every time, a kept package too: what follows installs from it.
if ! verdict="$(joinery-agent verify-package "$PKG" 2>&1)"; then
    refuse signature "package ${WANTED} is refused: $(printf '%s' "$verdict" | tail -n 1 | cut -c1-200)"
fi
# Only what is signed says which package this is.
WANTED="$(package_version)"
version_ok "$WANTED" || refuse signature "the package names no version"
if [ -n "$TAKEN" ] && older "$WANTED" "$TAKEN"; then
    refuse older "${SERVER} sent package ${WANTED}, older than ${TAKEN} here; an older package is never put back"
fi
[ "$WANTED" = "$TAKEN" ] && take "package ${WANTED} is what this server runs"

NEW_DNS="${PKG}/provisioning/dns-server-bin/scrolldaddy-dns-$(uname -m)"
NEW_UNIT="${PKG}/provisioning/scrolldaddy-dns.service"
NEW_CADDY="${PKG}/provisioning/caddy-bin/scrolldaddy-caddy-$(uname -m)"
for f in "$NEW_DNS" "$NEW_UNIT" "$NEW_CADDY"; do
    [ -f "$f" ] || refuse no_program "package ${WANTED} has no $(basename "$f")"
done

# --- does either program differ from the one here? ----------------------------------------------
DNS_KEY="$(cat "$NEW_DNS" "$NEW_UNIT" | sha256sum | cut -d' ' -f1)"
CADDY_KEY="$(hash_of "$NEW_CADDY")"
need_dns=0; need_caddy=0; refused_before=""; AGAIN=""
leave_out() {  # KIND KEY
    refused_before="${refused_before:-$(put_back_reason "$1" "$2")}"
    again_with "$2"
}
if ! cmp -s "$NEW_DNS" "$DNS_BIN" || ! cmp -s "$NEW_UNIT" "$DNS_UNIT_FILE"; then need_dns=1; fi
cmp -s "$NEW_CADDY" "$CADDY_BIN" || need_caddy=1
# One that is still in place because its put-back is not finished is refused all
# the same: taken for current, it would go to the other server next.
if { [ "$need_dns" = 1 ] || [ -f "${SWAPPING}.dns" ]; } && barred dns "$DNS_KEY"; then need_dns=0; leave_out dns "$DNS_KEY"; fi
if { [ "$need_caddy" = 1 ] || [ -f "${SWAPPING}.caddy" ]; } && barred caddy "$CADDY_KEY"; then need_caddy=0; leave_out caddy "$CADDY_KEY"; fi
settled() {  # WORDS: everything this package can bring is in
    if [ -n "$refused_before" ]; then
        TRIED="$WANTED"
        rm -rf "${PACKAGE:?}"
        finish rolled_back "$refused_before" "package ${WANTED} still carries the ${refused_before%_once} program that was put back here; that one is $([ "$refused_before" = "${refused_before%_once}" ] && echo "not tried again" || echo "tried once more on a later night")"
    fi
    take "$1"
}
if [ "$need_dns$need_caddy" = 00 ] && [ "$CMD" != first ]; then
    settled "package ${WANTED} changes neither program"
fi

# --- a server being set up ----------------------------------------------------------------------
prime() {  # the new DNS program beside the running one, as its own user
    local args=(--prime) missing=0
    # A list the running program already does without is no reason to stop, nor is
    # one on a new server, or on one that is down since a swap: it blocks with the
    # others, and /health names it.
    if [ "$CMD" = first ] || [ -f "${SWAPPING}.dns" ]; then
        missing=1
    elif [ "$(local_health)" = 200 ]; then
        missing="$(python3 -I -c '
import json, sys
with open(sys.argv[1], encoding="utf-8") as f:
    print(len(json.load(f).get("blocklists_missing") or []))' "${WORK}/health" 2> /dev/null)"
    fi
    [[ "$missing" =~ ^[1-9][0-9]*$ ]] && args+=(--allow-missing)
    install -m 755 "$NEW_DNS" "${DNS_BIN}.new" || return 1
    # The first to go when memory runs short is this one, never the one serving.
    systemd-run --quiet --wait --pipe --collect \
        -p User="$DNS_USER" -p Group="$DNS_USER" -p EnvironmentFile="$ENV_FILE" \
        -p StateDirectory=scrolldaddy -p StateDirectoryMode=0750 \
        -p OOMScoreAdjust=1000 -p Nice=10 -p RuntimeMaxSec=30min \
        "${DNS_BIN}.new" "${args[@]}"
}
examples() {
    install -m 644 "${PKG}/provisioning/scrolldaddy.env.example" "${ETC}/scrolldaddy.env.example"
    install -m 644 "${PKG}/provisioning/dns.json.example" "${ETC}/dns.json.example"
}
if [ "$CMD" = first ]; then
    say "filling the cache: every site's devices and every blocklist, a few minutes"
    prime || not_ready prime "the new DNS program could not fill its cache or failed its own check (above)"
    put_in "$NEW_DNS" "$DNS_BIN" 755 && put_in "$NEW_UNIT" "$DNS_UNIT_FILE" 644 && put_in "$NEW_CADDY" "$CADDY_BIN" 755 \
        || not_ready install "the programs could not be put in place"
    examples
    systemctl daemon-reload
    systemctl enable "$DNS_UNIT" "$CADDY_UNIT" > /dev/null 2>&1
    systemctl restart "$DNS_UNIT"
    dns_serves old || not_ready dns "the DNS program does not answer; see: journalctl -u ${DNS_UNIT} -n 30"
    systemctl restart "$CADDY_UNIT"
    if ! caddy_serves old 180; then
        say "WARNING - https://$(public_name)/health does not answer here yet. Its certificate needs the Cloudflare token; see: journalctl -u ${CADDY_UNIT} -n 30"
    fi
    take "package ${WANTED} is installed and serving"
fi

# --- whose turn is it? ----------------------------------------------------------------------------
if ! systemctl is-enabled --quiet "$DNS_UNIT" 2> /dev/null; then
    finish waiting stopped "the DNS service is switched off here; the update waits until it is on"
fi
PEER="$(env_value SCD_PEER_URL)"
PEER="${PEER%/}"
[ -z "$PEER" ] || [[ "$PEER" =~ ^https://[A-Za-z0-9] ]] \
    || finish waiting peer_url "SCD_PEER_URL is not an https:// address, so the other DNS server cannot be asked"
# The other server's Caddy admits this one by its IPv4 address, so it is asked
# over IPv4, as the DNS program asks it.
peer_health() {  # into $WORK/peer; true when the other server answers and filters
    [ -z "$PEER" ] || [ "$(http_code -4 --max-time 10 --max-filesize 1000000 -o "${WORK}/peer" "${PEER}/health")" = 200 ]
}
# Said before looking, and by both: of two that begin at the same moment at least
# one sees the other, and waits. What a run cut short left there is no news after
# a quarter of an hour.
alone_now() {  # KIND: ends the look unless the other server serves and changes nothing now
    local at
    record swapping "$1"
    peer_health || finish waiting peer_down "the other DNS server stopped answering; the one that works is not touched"
    [ -n "$PEER" ] && [ "$(json_get "${WORK}/peer" update_state)" = swapping ] || return 0
    at="$(time_of "${WORK}/peer" update_checked)"
    [ -n "$at" ] && [ $(( $(now) - at )) -lt 900 ] && [ $(( at - $(now) )) -lt 900 ] || return 0
    finish waiting peer_swapping "the other DNS server is changing a program at this moment"
}
ip_number() { local a b c d; IFS=. read -r a b c d <<< "$1"; echo $(( (a << 24) + (b << 16) + (c << 8) + d )); }
is_ipv4() { [[ "$1" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; }
is_private() { [[ "$1" =~ ^(10\.|127\.|169\.254\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]; }
if [ -n "$PEER" ]; then
    peer_health || finish waiting peer_down "the other DNS server does not answer, or answers unfiltered; the one that works is not touched"
    peer_package="$(json_get "${WORK}/peer" update_package)"
    if [ "$(json_get "${WORK}/peer" update_state)" = rolled_back ] && [ "$(json_get "${WORK}/peer" update_tried)" = "$WANTED" ]; then
        finish waiting peer_put_back "the other DNS server had to put package ${WANTED} back"
    fi
    if version_ok "$peer_package" && ! older "$peer_package" "$WANTED"; then
        peer_at="$(time_of "${WORK}/peer" update_taken)"
        if [ -z "$peer_at" ] || [ $(( $(now) - peer_at )) -lt "$HOUR" ]; then
            finish waiting peer_first "the other DNS server took package ${peer_package} less than an hour ago"
        fi
    else
        # It does not have it yet: the higher public IPv4 address goes first.
        # Both work out the same answer.
        peer_host="${PEER#*://}"; peer_host="${peer_host%%[:/]*}"
        peer_ip="$(getent ahostsv4 "$peer_host" 2> /dev/null | awk 'NR == 1 {print $1}')"
        own_ip="$(ip -4 -o route get 1.1.1.1 2> /dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p')"
        if ! is_ipv4 "$peer_ip" || ! is_ipv4 "$own_ip" || is_private "$own_ip" || is_private "$peer_ip" || [ "$own_ip" = "$peer_ip" ]; then
            finish waiting address "which of the two DNS servers goes first cannot be told from their addresses (${own_ip:-none here}, ${peer_ip:-none for ${peer_host}})"
        fi
        [ "$(ip_number "$own_ip")" -gt "$(ip_number "$peer_ip")" ] \
            || finish waiting peer_first "package ${WANTED} goes to the other DNS server first"
    fi
fi
install -d -m 700 "$PREVIOUS" || not_ready install "no folder for the previous programs"

# --- the DNS program ------------------------------------------------------------------------------
if [ "$need_dns" = 1 ]; then
    say "trying the DNS program of package ${WANTED} beside the running one"
    prime || not_ready prime "the new DNS program could not fill its cache or failed its own check (above)"
    new_version="$("${DNS_BIN}.new" --version 2> /dev/null | sed -n 's/^scrolldaddy-dns \([0-9A-Za-z.-]*\)$/\1/p')"
    # The cache took minutes: the other server may have gone away meanwhile.
    alone_now dns
    # A put-back still under way: the one kept is the good one, not what is in place.
    [ -f "${SWAPPING}.dns" ] \
        || { install -m 700 "$DNS_BIN" "${PREVIOUS}/scrolldaddy-dns" && install -m 600 "$DNS_UNIT_FILE" "${PREVIOUS}/scrolldaddy-dns.service"; } \
        || not_ready install "the running DNS program could not be kept"
    echo "${DNS_KEY} ${WANTED} $(put_backs "$DNS_KEY")" > "${SWAPPING}.dns"
    if put_in "$NEW_DNS" "$DNS_BIN" 755 && put_in "$NEW_UNIT" "$DNS_UNIT_FILE" 644 && restart_dns && dns_serves new "$new_version"; then
        cleared "$DNS_KEY"
        rm -f "${SWAPPING}.dns"
        examples
        say "the DNS program ${new_version} serves"
    else
        rolled_back dns "$DNS_KEY"
    fi
fi

# --- Caddy ------------------------------------------------------------------------------------------
# The new Caddy must know the Cloudflare module and accept this server's own
# configuration, tried as Caddy's own user: root would leave files it cannot
# write. The token goes to it as it does to the service, in its environment,
# read from the unit's own settings; never on a command line or in a file.
caddy_accepts() {
    install -m 755 "$NEW_CADDY" "${CADDY_BIN}.new" || return 1
    grep -qx 'dns.providers.cloudflare' <<< "$(runuser -u "$CADDY_USER" -- "${CADDY_BIN}.new" list-modules 2> /dev/null)" || return 1
    python3 -I - "$CADDY_UNIT" "$CADDY_USER" "${CADDY_BIN}.new" "$CADDYFILE" <<'PY'
import os, shlex, subprocess, sys
unit, user, caddy, config = sys.argv[1:5]
env = {'PATH': os.environ['PATH'], 'HOME': '/var/lib/caddy', 'LC_ALL': 'C'}
text = subprocess.run(['systemctl', 'cat', unit], capture_output=True, text=True).stdout
for line in text.splitlines():
    if line.strip().startswith('Environment='):
        for pair in shlex.split(line.strip()[len('Environment='):]):
            name, eq, value = pair.partition('=')
            if eq:
                env[name] = value
done = subprocess.run(['runuser', '-u', user, '--', caddy, 'validate', '--config', config, '--adapter', 'caddyfile'],
                      env=env, capture_output=True, text=True, timeout=120)
if done.returncode != 0:
    said = (done.stderr or done.stdout).strip().splitlines()
    said = said[-1] if said else 'no reason given'
    for name, value in env.items():
        if len(value) >= 12 and name not in ('PATH', 'HOME'):
            said = said.replace(value, '***')
    print('the new Caddy says: ' + said[:300])
sys.exit(done.returncode)
PY
}
if [ "$need_caddy" = 1 ]; then
    [ -n "$(public_name)" ] || not_ready caddy_name "the Caddyfile has no address after the scrolldaddy-dns mark to check Caddy by"
    # While its put-back is what does not serve, the new one may be what helps.
    [ -f "${SWAPPING}.caddy" ] || caddy_serves old 10 || not_ready caddy_before "the Caddy running here does not serve $(public_name), so a new one could not be judged"
    caddy_accepts || not_ready caddy_config "the new Caddy does not accept this server's configuration"
    alone_now caddy
    [ -f "${SWAPPING}.caddy" ] || install -m 700 "$CADDY_BIN" "${PREVIOUS}/caddy" || not_ready install "the running Caddy could not be kept"
    echo "${CADDY_KEY} ${WANTED} $(put_backs "$CADDY_KEY")" > "${SWAPPING}.caddy"
    if put_in "$NEW_CADDY" "$CADDY_BIN" 755 && systemctl restart "$CADDY_UNIT" && caddy_serves new; then
        cleared "$CADDY_KEY"
        rm -f "${SWAPPING}.caddy"
        say "the new Caddy serves"
    else
        rolled_back caddy "$CADDY_KEY"
    fi
fi
settled "package ${WANTED} is in: this server runs what it carries"
