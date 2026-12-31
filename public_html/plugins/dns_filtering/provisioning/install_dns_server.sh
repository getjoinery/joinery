#!/usr/bin/env bash
#
# install_dns_server.sh - the part of a DNS server that is root's: the timer
# that keeps its programs current, and setting a new server up
# (specs/dns_servers_update_themselves.md WP3).
#
# Version: 1.0
#
#   install_dns_server.sh --machine ROOT
#       What the host's installers run from the agent's bundle, after each new
#       bundle and once a day. On a DNS server (it has
#       /etc/scrolldaddy/scrolldaddy.env) it holds the update timer in place;
#       anywhere else it does nothing and says nothing.
#
#   install_dns_server.sh setup --reboot-time=HH:MM
#       Set this machine up as a DNS server, run by hand as root from the
#       bundle. Asks for the sites, the names and the Cloudflare token; what is
#       already in place is kept and not asked for again, so a run that stopped
#       can be run again. The programs come from the released dns_filtering
#       package, checked by the agent (dns_server_update.sh first).
#       --reboot-time: the hour (UTC) this server reboots itself when an update
#       needs it. Two servers take different hours, and each updates its
#       programs in the four hours before its own.
#
# A test, never root, runs --machine under DNS_UPDATE_ROOT, as
# dns_server_update.sh does.

set -uo pipefail
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TROOT=""
if [ "$(id -u)" -ne 0 ] && [ -n "${DNS_UPDATE_ROOT:-}" ]; then
    TROOT="${DNS_UPDATE_ROOT%/}"
fi
ETC="${TROOT}/etc/scrolldaddy"
ENV_FILE="${ETC}/scrolldaddy.env"
UNIT=joinery-dns-update
SERVICE_FILE="${TROOT}/etc/systemd/system/${UNIT}.service"
TIMER_FILE="${TROOT}/etc/systemd/system/${UNIT}.timer"

say() { echo "dns server: $*"; }
die() { echo "dns server: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || [ -n "$TROOT" ] || die "run as root"

# --- the timer ---------------------------------------------------------------------------
remove_timer() {
    [ -f "$TIMER_FILE" ] || [ -f "$SERVICE_FILE" ] || return 0
    systemctl disable --now "${UNIT}.timer" > /dev/null 2>&1 || true
    rm -f "${TIMER_FILE:?}" "${SERVICE_FILE:?}"
    systemctl daemon-reload > /dev/null 2>&1 || true
    say "this is no DNS server any more; its update timer is removed"
}

write_unit() {  # FILE TEXT: true when it changed
    [ -f "$1" ] && [ "$(cat "$1")" = "$2" ] && return 1
    mkdir -p "$(dirname "$1")" && printf '%s\n' "$2" > "${1}.new" && chmod 644 "${1}.new" && mv -f "${1}.new" "$1" \
        || die "${1} could not be written"
}

install_timer() {
    local p owner mode changed=0
    # A root timer runs the updater as root: it must be root's alone, as the
    # bundle it ships in is.
    if [ -z "$TROOT" ]; then
        for p in "$HERE" "${HERE}/dns_server_update.sh"; do
            read -r owner mode < <(stat -L -c '%u %a' "$p")
            [ "$owner" = 0 ] && [ $(( 8#$mode & 8#022 )) -eq 0 ] || die "${p} is not root's alone; the update timer was not installed"
        done
    fi
    write_unit "$SERVICE_FILE" "$(cat <<UNIT_EOF
# Written by install_dns_server.sh (specs/dns_servers_update_themselves.md WP3).
[Unit]
Description=Joinery: keep this DNS server's programs at the released version
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/bin/bash ${HERE}/dns_server_update.sh run
Nice=10
TimeoutStartSec=1h
UNIT_EOF
)" && changed=1
    write_unit "$TIMER_FILE" "$(cat <<'UNIT_EOF'
# Written by install_dns_server.sh. The updater itself keeps to the quiet hours.
[Unit]
Description=Joinery: look for newer DNS server programs every 15 minutes

[Timer]
OnCalendar=*:0/15
OnBootSec=1min
RandomizedDelaySec=1min
AccuracySec=5s

[Install]
WantedBy=timers.target
UNIT_EOF
)" && changed=1
    [ "$changed" -eq 0 ] || systemctl daemon-reload || die "systemd did not reload"
    if ! systemctl is-enabled --quiet "${UNIT}.timer" 2> /dev/null || ! systemctl is-active --quiet "${UNIT}.timer" 2> /dev/null; then
        systemctl enable --now "${UNIT}.timer" > /dev/null 2>&1 || die "the update timer could not be enabled"
        changed=1
    fi
    if [ "$changed" -eq 1 ]; then
        say "the update timer is installed: it looks every 15 minutes in this server's quiet hours"
    else
        say "the update timer is current"
    fi
}

case "${1:-}" in
    --machine)
        if [ -f "$ENV_FILE" ]; then install_timer; else remove_timer; fi
        exit 0 ;;
    setup) ;;
    *) echo "usage: install_dns_server.sh --machine ROOT | setup --reboot-time=HH:MM" >&2; exit 2 ;;
esac

# --- setup -----------------------------------------------------------------------------------
[ -z "$TROOT" ] || die "setup changes the machine it runs on; a test cannot run it"
shift
REBOOT_TIME=""
for arg in "$@"; do
    case "$arg" in
        --reboot-time=*) REBOOT_TIME="${arg#--reboot-time=}" ;;
        *) die "unknown argument ${arg}" ;;
    esac
done
[ -n "$REBOOT_TIME" ] || REBOOT_TIME="$(head -n 1 "${ETC}/reboot_time" 2> /dev/null)"
[[ "$REBOOT_TIME" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] \
    || die "say when this server may reboot itself, in UTC: --reboot-time=09:00 (its partner takes another hour)"
[ "$(uname -m)" = x86_64 ] || die "the DNS programs are built for x86_64 only"
command -v joinery-agent > /dev/null 2>&1 || die "the Joinery agent is not installed here; it checks the programs' signatures"
if systemctl is-active --quiet scrolldaddy-dns; then
    die "the DNS service already runs here; to update it: bash ${HERE}/dns_server_update.sh now"
fi

CADDYFILE=/etc/caddy/Caddyfile
CADDY_BIN=/usr/bin/caddy
TOKEN_DIR=/etc/systemd/system/caddy.service.d
TOKEN_FILE="${TOKEN_DIR}/cloudflare.conf"
MARK='# scrolldaddy-dns'
NAME_RE='^[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}$'
# Only where a question has to be asked.
need_terminal() { [ -t 0 ] || die "this needs an answer typed in: run it in a terminal"; }
ask() {  # QUESTION VARIABLE [secret]: until something is typed
    local value=""
    need_terminal
    while [ -z "$value" ]; do
        if [ "${3:-}" = secret ]; then
            read -r -s -p "  $1: " value || die "no answer"
            echo
        else
            read -r -p "  $1: " value || die "no answer"
        fi
    done
    printf -v "$2" '%s' "$value"
}
ask_optional() { local value=""; need_terminal; read -r -p "  $1: " value || die "no answer"; printf -v "$2" '%s' "$value"; }
# A value for systemd's EnvironmentFile= and Environment= lines.
quoted() { local v="${1//\\/\\\\}"; printf '"%s"' "${v//\"/\\\"}"; }

say "the service's user and folders"
id scrolldaddy > /dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin scrolldaddy || die "the scrolldaddy user could not be made"
install -d -m 755 "$ETC" || die "${ETC} could not be made"
install -d -m 755 -o scrolldaddy -g scrolldaddy /var/log/scrolldaddy /var/log/scrolldaddy/queries || die "the log folder could not be made"
[ -f "${ETC}/dns.json" ] || install -m 644 "${HERE}/dns.json.example" "${ETC}/dns.json" || die "${ETC}/dns.json could not be written"

if [ ! -f "$ENV_FILE" ]; then
    echo
    echo "Sites. On each Joinery site this server filters for, put this server's IPv4"
    echo "address in the DNS Filtering settings, then issue it a key under 'DNS server"
    echo "access'. Paste the line shown there; several sites are separated by commas."
    ask "Sites (not shown as you type)" SITES secret
    echo
    echo "The other DNS server, for a pair: its own address, such as"
    echo "https://dns2.example.com. Leave it empty for a server on its own."
    ask_optional "The other DNS server" PEER
    [ -z "$PEER" ] || [[ "$PEER" =~ ^https://[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}$ ]] || die "that is not an address such as https://dns2.example.com"
    API_KEY="$(openssl rand -hex 32)" && [ "${#API_KEY}" -eq 64 ] || die "no API key could be made"
    (
        umask 077
        while IFS= read -r line; do
            case "$line" in
                SCD_JOINERY_SITES=*) printf 'SCD_JOINERY_SITES=%s\n' "$(quoted "$SITES")" ;;
                SCD_PEER_URL=*)      printf 'SCD_PEER_URL=%s\n' "$PEER" ;;
                SCD_API_KEY=*)       printf 'SCD_API_KEY=%s\n' "$API_KEY" ;;
                *)                   printf '%s\n' "$line" ;;
            esac
        done < "${HERE}/scrolldaddy.env.example" > "${ENV_FILE}.new"
    ) && chown root:scrolldaddy "${ENV_FILE}.new" && chmod 640 "${ENV_FILE}.new" && mv -f "${ENV_FILE}.new" "$ENV_FILE" \
        || die "${ENV_FILE} could not be written"
    say "${ENV_FILE} is written; its SCD_API_KEY is what the site's settings ask for"
else
    say "${ENV_FILE} is kept as it is"
fi

# Ubuntu's caddy package brings the service, its user and /etc/caddy. Its
# program is moved aside (dpkg-divert), so an update of the package cannot put
# the stock one, which cannot renew these certificates, back over ours.
if [ ! -f /usr/lib/systemd/system/caddy.service ]; then
    say "installing Ubuntu's caddy package"
    apt-get update -q > /dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -q caddy > /dev/null || die "Ubuntu's caddy package could not be installed"
fi
grep -q "${CADDY_BIN}.default" <<< "$(dpkg-divert --list "$CADDY_BIN" 2> /dev/null)" \
    || dpkg-divert --local --divert "${CADDY_BIN}.default" --rename --add "$CADDY_BIN" > /dev/null || die "Caddy's own program could not be moved aside"

if ! grep -q "^${MARK}" "$CADDYFILE" 2> /dev/null; then
    echo
    echo "The public name people's devices use, such as dns.example.com. Its zone is on"
    echo "Cloudflare, and it has an A record for each DNS server."
    ask "Public name" NAME
    [[ "$NAME" =~ $NAME_RE ]] || die "that is not a name such as dns.example.com"
    echo
    echo "This server's own name, such as dns1.example.com: the site and the other DNS"
    echo "server reach it there. Then the addresses they call from, separated by spaces."
    ask "This server's own name" OWN
    [[ "$OWN" =~ $NAME_RE ]] || die "that is not a name such as dns1.example.com"
    ask "Addresses that may call it" CALLERS
    python3 -I -c 'import ipaddress, sys; [ipaddress.ip_network(a, strict=False) for a in sys.argv[1].split()]' "$CALLERS" 2> /dev/null \
        || die "that is not a list of IP addresses"
    [ ! -f "$CADDYFILE" ] || cp -p "$CADDYFILE" "${CADDYFILE}.before-scrolldaddy"
    cat > "${CADDYFILE}.new" <<CADDY_EOF
${MARK} — written by install_dns_server.sh setup; yours to change
${NAME} {
    tls {
        dns cloudflare {env.CF_API_TOKEN}
    }
    handle /resolve/* {
        reverse_proxy localhost:8053
    }
    handle /health {
        reverse_proxy localhost:8053
    }
    respond 404
}

# The resolver's API for the site and the other DNS server. /stats is not
# passed on: the resolver answers it to localhost only, and every request
# through Caddy comes from localhost.
${OWN} {
    tls {
        dns cloudflare {env.CF_API_TOKEN}
    }
    @api {
        remote_ip ${CALLERS}
        path /device/* /reload /cache/flush /test /health
    }
    handle @api {
        reverse_proxy localhost:8053
    }
    respond 403
}
CADDY_EOF
    chmod 644 "${CADDYFILE}.new" && mv -f "${CADDYFILE}.new" "$CADDYFILE" || die "${CADDYFILE} could not be written"
else
    say "${CADDYFILE} is kept as it is"
fi
if [ ! -f "$TOKEN_FILE" ]; then
    echo
    echo "A Cloudflare API token with Zone / DNS / Edit on that name's zone. Only root"
    echo "can read where it is kept (${TOKEN_FILE})."
    ask "Cloudflare API token (not shown as you type)" TOKEN secret
    [[ "$TOKEN" =~ ^[A-Za-z0-9_-]{20,}$ ]] || die "that is not a Cloudflare API token"
    mkdir -p "$TOKEN_DIR" && (umask 077; printf '[Service]\nEnvironment=%s\n' "$(quoted "CF_API_TOKEN=${TOKEN}")" > "${TOKEN_FILE}.new") \
        && mv -f "${TOKEN_FILE}.new" "$TOKEN_FILE" || die "${TOKEN_FILE} could not be written"
fi

# The firewall: SSH, Caddy's two ports, and 853 only while DNS-over-TLS is set
# up, since nothing listens there otherwise. 8053 stays shut.
if command -v ufw > /dev/null 2>&1; then
    ufw allow ssh > /dev/null; ufw allow 80/tcp > /dev/null; ufw allow 443/tcp > /dev/null
    if grep -qE '^SCD_DOT_CERT_FILE="?[^"[:space:]]' "$ENV_FILE"; then ufw allow 853/tcp > /dev/null; fi
    ufw --force enable > /dev/null || die "the firewall could not be turned on"
    say "the firewall lets in SSH, 80 and 443"
fi

printf '%s\n' "$REBOOT_TIME" > "${ETC}/reboot_time"
cat > /etc/apt/apt.conf.d/52scrolldaddy-reboot <<APT_EOF
// Written by install_dns_server.sh: reboot when an update needs it, at this
// server's own hour (UTC), never two DNS servers together.
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-WithUsers "true";
Unattended-Upgrade::Automatic-Reboot-Time "${REBOOT_TIME}";
APT_EOF
chmod 644 "${ETC}/reboot_time" /etc/apt/apt.conf.d/52scrolldaddy-reboot

bash "${HERE}/dns_server_update.sh" first || die "the programs are not in yet (above); put it right and run setup again"
install_timer
say "this DNS server is set up"
