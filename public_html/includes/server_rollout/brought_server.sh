#!/usr/bin/env bash
#
# brought_server.sh - set up a server you already have as one of this site's
# servers (specs/server_rollouts.md D4).
#
# Served by GET /api/v1/rollout/script?payload=<key>, the same for everyone:
# this site's address and the payload are written in, and nothing of any one
# run. Run it as root on a fresh Ubuntu 26.04 server with a public address of
# its own:
#
#   bash -c "$(curl -fsS 'https://<site>/api/v1/rollout/script?payload=<key>')"
#
# It checks the machine, says what the payload will do to it, asks for the
# code shown on the site's page (never on a command line), shows a short code
# of its own and waits while the owner confirms on the page that this is their
# server. Then it fetches the payload's own first-boot script under the code,
# runs it in the background (systemd-run: the payload may end this session,
# as a relay does by removing the SSH server) and follows its log.
#
# The same script with the code filled in can be pasted into a provider's
# "user data" or "startup script" box; it then prints its short code to the
# server's console.
#
# Version: 1.4 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.3 - a server whose confirmed address is on none of its interfaces (behind NAT) stops before setting
#                anything up, and says why to the site (reviewer2 Z2)
# Version: 1.2 - the linking gives up on a family only after its second failed try; a site error is printed every
#                minute while waiting (reviewer2 Y10)
# Version: 1.1 - the short code from python3's secrets (tr | head died of SIGPIPE under pipefail); asked every
#                10 s, IPv4 and IPv6 in turn; only a refusal stops the wait; the other family linked with retries
# Version: 1.0
set -euo pipefail

PLANE="__PLANE__"
PAYLOAD="__PAYLOAD__"
CODE="__CODE__"
UNIT="joinery-rollout-${PAYLOAD//_/-}"
DIR="/root/joinery-rollout"

say() { echo "joinery: $*"; }
stop() { echo "joinery: STOPPED: $*" >&2; exit 1; }

[[ "${EUID}" -eq 0 ]] || stop "run this as root."

# --- the machine ---------------------------------------------------------------------
. /etc/os-release 2>/dev/null || stop "this does not look like Ubuntu (no /etc/os-release)."
[[ "${ID:-}" == "ubuntu" && "${VERSION_ID:-}" == "26.04" ]] \
    || stop "this needs Ubuntu 26.04; this server runs ${PRETTY_NAME:-something else}."
if [[ -d /opt/joinery-relay ]] || compgen -G "/var/www/html/*/public_html/serve.php" >/dev/null \
        || [[ -x /usr/local/bin/joinery-agent ]]; then
    stop "a Joinery site, relay or agent is already on this server. Use a fresh server, or re-image this one first."
fi
for tool in curl python3 systemd-run journalctl; do
    command -v "${tool}" >/dev/null 2>&1 || stop "${tool} is missing; a stock Ubuntu 26.04 image has it."
done

# --- what it will do -------------------------------------------------------------------
cat <<'NOTICE_END'
__NOTICE__
NOTICE_END
echo

# --- the code --------------------------------------------------------------------------
if [[ "${CODE}" == "__CODE""__" ]]; then
    { : </dev/tty; } 2>/dev/null || stop "no terminal to ask for the code on; paste the copy with the code filled in instead."
    read -r -s -p "Paste the code shown on the page, then press Enter: " CODE < /dev/tty || stop "no code was given."
    echo
fi
[[ "${CODE}" =~ ^[0-9]+-[0-9a-f]{64}$ ]] || stop "that is not the code from the page."
mkdir -p "${DIR}"
chmod 700 "${DIR}"
umask 077
printf '%s' "${CODE}" > "${DIR}/code"
umask 022

# --- which server this is ----------------------------------------------------------------
MATCH="$(python3 -c 'import secrets
a = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"
s = "".join(secrets.choice(a) for _ in range(6))
print(s[:4] + "-" + s[4:])')"
[[ "${MATCH}" =~ ^[A-Z0-9]{4}-[A-Z0-9]{2}$ ]] || stop "could not make a short code."
say "This server shows the code ${MATCH}."
say "On the page, check that the server it lists shows ${MATCH}, then confirm it. Waiting..."

# One call to hello: prints the answer's body, then its HTTP status on a line
# of its own (000 when nothing answered). $1: -4, -6 or ''; $2: the JSON body.
hello() {
    curl -sS ${1} --max-time 30 -w '\n%{http_code}' -H 'Content-Type: application/json' --data-binary "${2}" \
        "${PLANE%/}/api/v1/rollout/hello" 2>/dev/null || printf '\n000'
}
field() {
    python3 -c 'import json,sys
try:
    d = json.load(sys.stdin)
except Exception:
    sys.exit(0)
if not isinstance(d, dict):
    sys.exit(0)
inner = d.get("data") if isinstance(d.get("data"), dict) else {}
v = inner.get(sys.argv[1]) or d.get(sys.argv[1]) or ""
print(v if isinstance(v, str) else "")' "$1"
}

# Asked every 10 seconds until confirmed, for up to two hours. Every third
# round goes over IPv4 and IPv6 in turn, so the page lists this server by
# both addresses (with the same short code) and either can be confirmed.
# Only a refusal stops the wait: a network failure, a busy site (429) or a
# server error is asked again.
BODY="{\"code\":\"${CODE}\",\"match\":\"${MATCH}\"}"
deadline=$(( $(date +%s) + 7200 ))
round=0
answer=""
while :; do
    round=$((round + 1))
    family=""
    case $((round % 3)) in 1) family="-4";; 2) family="-6";; esac
    raw="$(hello "${family}" "${BODY}")"
    status="${raw##*$'\n'}"
    answer="${raw%$'\n'*}"
    state="$(printf '%s' "${answer}" | field state)"
    if [[ "${state}" == "go" ]]; then
        break
    fi
    if [[ "${status}" =~ ^4[0-9][0-9]$ && "${status}" != "429" && "${status}" != "408" ]]; then
        stop "the site refused this server: $(printf '%s' "${answer}" | field error)"
    fi
    # The site's own trouble is said now and then, so a long wait has a reason.
    if [[ "${status}" =~ ^5[0-9][0-9]$ && $((round % 6)) -eq 0 ]]; then
        say "the site answered ${status}: $(printf '%s' "${answer}" | field error) Still trying."
    fi
    [[ "$(date +%s)" -lt "${deadline}" ]] || stop "nobody confirmed this server within two hours."
    sleep 10
done
say "Confirmed."

# The site believes this server only at the address it sees it at. A server
# behind another machine's address (a private address on its own interface)
# would install and then never be believed: stop now, and tell the site why.
CONFIRMED_AT="$(printf '%s' "${answer}" | field address)"
if [[ -n "${CONFIRMED_AT}" ]] && ! grep -qixF "${CONFIRMED_AT}" < <(ip -o addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1); then
    why="the site sees this server at ${CONFIRMED_AT}, which no interface here holds: it reaches the internet through another machine's address. It needs a public address of its own."
    umask 077
    printf 'X-Joinery-Rollout-Token: %s\n' "${CODE#*-}" > "${DIR}/header"
    umask 022
    python3 -c 'import json,sys; print(json.dumps({"run_id": sys.argv[1], "log": sys.argv[2]}))' "${CODE%%-*}" "${why}" \
        | curl -sS --max-time 30 -H @"${DIR}/header" -H 'Content-Type: application/json' --data-binary @- \
            "${PLANE%/}/api/v1/rollout/failed" >/dev/null 2>&1 || true
    rm -f "${DIR}/header" "${DIR}/code"
    stop "${why}"
fi

# The other address family is linked with the value handed over the confirmed
# one, tried a few times: a call the build later makes over it is believed
# only once it is linked.
LINK="$(printf '%s' "${answer}" | field link)"
CONFIRMED="$(printf '%s' "${answer}" | field address)"
if [[ -n "${LINK}" ]]; then
    other="-6"; [[ "${CONFIRMED}" == *:* ]] && other="-4"
    for attempt in 1 2 3 4 5; do
        raw="$(hello "${other}" "{\"code\":\"${CODE}\",\"match\":\"${MATCH}\",\"link\":\"${LINK}\"}")"
        linked="$(printf '%s' "${raw%$'\n'*}" | field state)"
        # A family with no route fails at once every time: give up on it
        # from the second try, so one dropped call does not end the linking.
        [[ "${linked}" == "linked" ]] && break
        [[ "${raw##*$'\n'}" == "000" && "${attempt}" -ge 2 ]] && break
        sleep 3
    done
fi

# --- the payload's own script, in the background -----------------------------------------
umask 077
printf '%s' "${answer}" | python3 -c 'import json,sys
d = json.load(sys.stdin); d = d.get("data", d)
sys.stdout.write(d["script"])' > "${DIR}/first_boot.sh"
umask 022
rm -f "${DIR}/code"
systemctl reset-failed "${UNIT}" >/dev/null 2>&1 || true
systemd-run --unit="${UNIT}" --collect --quiet bash "${DIR}/first_boot.sh"
say "Setting up in the background (unit ${UNIT}). Following its log; Ctrl-C stops following, not the setup."
say "If this session ends, the setup carries on; this site shows when it is done."
journalctl -fu "${UNIT}" --no-pager &
follow=$!
while systemctl is-active --quiet "${UNIT}" || [[ "$(systemctl show -p ActiveState --value "${UNIT}" 2>/dev/null)" == "activating" ]]; do
    sleep 5
done
sleep 2
kill "${follow}" >/dev/null 2>&1 || true
say "Finished. The site's page says whether it was accepted."
