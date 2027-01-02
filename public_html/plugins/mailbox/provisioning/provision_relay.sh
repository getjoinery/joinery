#!/usr/bin/env bash
#
# provision_relay.sh - installer + configurator for a HARDENED INGEST RELAY.
#
# Sibling of install_email.sh (colocated mode). This builds the minimal, hardened,
# disposable VPS that fronts the public MX for a relay-fronted deployment: Postfix
# + rspamd + the Go sealing binary, and NOTHING else - no PHP, no
# database, no web, no application, no shell. It accepts mail, verifies it, seals
# it to the recipient's public key at acceptance, and spools ciphertext; the
# deployment's plane pulls its sealed blobs over HTTPS from the relay's own API.
#
# rspamd's local.d files come from rspamd_stateless.sh, the one configuration a
# deployment's own scanner writes too (spam_learning_in_core.md). Only
# comment text changed in them, no setting, so they moved no RELAY_VERSION; a
# relay picks up the text when it is next rebuilt.
#
# Version: 3.26 - rspamd comes from its makers' package source, and automatic updates take it from there: Ubuntu's
#                build of it gets no security fixes
# Version: 3.25 - the recipient lists have the last word: an address they do not name is refused. Mail is put off
#                while the queue's disk has under 512 MB free (queue_minfree), and a mailbox file of Postfix's own
#                holds at most 50 MB (mailbox_size_limit). Mail to two people of one domain reaches both
#                (joinery_destination_recipient_limit). A name below a tenant's domain is no domain of this relay's
#                (parent_domain_matches_subdomains, relay_transport). A pushed map holds plain addresses and domains
#                only, and a finished Direct delivery asks for room again, beside 1 GB kept free on the disk
# Version: 3.24 - the sealer is built with Go 1.27.5 and newer golang.org/x modules, which close known ways to slow
#                its web server down; a relay gets a new sealer only by being rebuilt
# Version: 3.23 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 3.22 - the sealer holds no forwarding code: a pushed map that asks the relay to forward is refused (one
#                accepted earlier still serves, its forwards told to try again), and the merge always closes outbound port 25; the sealer's outbound guard (Direct egress) refuses
#                every address outside the block the internet's addresses are given from
# Version: 3.21 - the request applier has no start limit: a few requests seconds apart tripped systemd's
#                default, which failed its path unit for good and left every later request (a tenant
#                add, a domain list, a removal) answered timeout; the applier clears stale leftovers
#                from the drop directory, which kept the unit firing
#                (specs/hosting_purchase_walkthrough_test.md, re-run finding 113)
# Version: 3.20 - the operator's tenant-remove takes force: a released slot's spool nobody will collect
#                is removed with it; removing a tenant already gone answers ok
#                (specs/hosting_paid_launch.md B6)
# Version: 3.19 - the identity's code as people compare it (SHA-256 of the public key, 16 bytes as hex) in the
#                banner and in /etc/issue, so the provider's console login screen shows it
#                (specs/relay_update_trust_step.md R4)
# Version: 3.18 - the seal-target statement signs the asking browser's challenge, so an answer cannot be shown again later
# Version: 3.17 - the sealer seals to X-Wing keys only: a 32-byte key in a map is refused as malformed
# Version: 3.16 - the sealer seals in the format each key names: a 1216-byte X-Wing key gets the v2 seal
#                (v2.seal. / v2.edgeseal.), a 32-byte key not yet rotated the v1; the routing map takes
#                both sizes; Direct decoys are X-Wing keys and the sealed-size ceiling is the v2 overhead
#                (specs/post_quantum_sealing.md WP3, Q8)
# Version: 3.15 - the sealer's outbound guard (Direct egress) refuses what the platform's and the sandboxed
#                plugin host's do, all three tested against tests/fixtures/outbound_address_cases.json:
#                192.0.0.0/24, 2001:db8::/32, Teredo, IPv4-translated, site-local and IPv6 benchmarking
#                and discard-only too, and judges a NAT64 or 6to4 address by the IPv4 address it carries.
# Version: 3.14 - the operator's ping on a shard reports the whole mail apps pass-through (every tenant by
#                slug, and the refusals that reach no tenant) instead of a tenant-shaped group about
#                a tenant called operator that said it had no mail name.
# Version: 3.13 - a shared shard passes mail programs through too (RelayVersion::PASSES_MAIL_APPS_SHARED): each
#                tenant under its slot's mail name, which the operator's signed tenant-add assigns
#                (tenants/<slug>/mx_hostname); the shard certifies a tenant only under that name; caps,
#                certificate records and the ping's mail_apps group are per tenant.
# Version: 3.12 - the mail apps pass-through dials the server's submission on 10465, not 465 (relay-serve's
#                mailAppsSubmissionTarget): cloud providers block outbound 25, 465 and 587, so the relay
#                could not reach the server's 465. Programs still use 465 here. The ping's mail_apps group
#                reports whether the server answers on each onward port (reaches_server), checked each minute.
# Version: 3.11 - the mail apps pass-through (RelayVersion::PASSES_MAIL_APPS): 993/tcp and 465/tcp are
#                open, and relay-serve splices a mail program's TLS, unopened, to the deployment's
#                server on the same port when the program names this relay's mail hostname
#                (one-tenant relays only); it also issues the gateway's certificate for that name
#                from a CSR the server sends (specs/mail_apps_plugin.md § Where programs connect).
# Version: 3.10 - Postfix's own address-extension stripping is off (recipient_delimiter empty): Ubuntu
#                ships it set to +, which made the recipient access map treat plain+anything@
#                as plain@ and accept it at SMTP time, only for the sealer to drop it afterwards.
#                A +tag is now taken only through the explicit rule for a handler alias.
# Version: 3.9 - a handler alias takes sub-addresses (RelayVersion::ACCEPTS_SUBADDRESSES): the
#                merge writes a regexp line per alias the map marks accepts_tag into the
#                regexp accept map (joinery-srs), and the sealer delivers boards+tag@ as boards@.
# Version: 3.8 - rspamd is the only program that checks mail (mail_checking_in_rspamd.md):
#                opendkim and opendmarc are not installed, and a relay that has them
#                loses them once Postfix names rspamd alone. rspamd stamps its verdicts
#                under the mail hostname, so --authserv-id must equal it. Its milter
#                listens on the loopback only, "local" means the relay itself, and
#                the GTUBE test string no longer makes it refuse a message.
#                A sender is refused only on Spamhaus's real "listed" answers; the bare
#                list names refused on any answer, including the error code Spamhaus
#                gives a resolver it will not serve. The status report says whether
#                Spamhaus answers this relay (relay_status.go).
# Version: 3.7 - GET /health on the 443 listener, open to all: the relay dials its own Postfix
#                over the loopback and answers 200 or 503 with disk and memory, so the
#                management node watches it without dialling port 25 (relay_health.go)
# Version: 3.6 - a message may be 25 MiB, the size the sealer seals (Postfix's own default
#                refused anything over 10 MB), and a bare line feed can no longer end a
#                message (smtpd_forbid_bare_newline, the SMTP smuggling guard).
# Version: 3.5 - the relay only receives (specs/relay_receive_only_forwarding.md): outbound
#                port 25 is dropped by the firewall and Postfix's default transport is an
#                error, set by the merge while no tenant still sends forward instructions
#                (a site older than the receive-only release keeps it open until it
#                upgrades). A tenant over its spool quota is refused at RCPT with a 4xx
#                (joinery-deferred, rewritten by collect-status) so its mail queues at the
#                sender, never in this relay's queue to bounce at expiry.
# Version: 3.4 - postmaster is accepted on a domain that refuses unmatched mail (RFC 5321;
#                the DMARC rua points at it): the merged access map lists
#                postmaster@<domain> OK, and the sealer stores it under the tenant's
#                transport key instead of refusing it after acceptance (a bounce). The
#                site files a report and drops anything else.
# Version: 3.3 - rspamd rbl.conf: DNS lists that cannot answer off (NiX Spam timed out
#                every lookup and held each scanned message 5-8s; SURBL/URIBL refuse
#                shared resolvers).
# Version: 3.2 - GET /relay/seal-target: the relay's signed word on which key it
#                seals a recipient's mail to, which the owner's browser checks
#                against the relay identity it pinned (specs/client_custody_mail.md
#                WP8). Fortress sealing at the relay needs 3.2 (RelayVersion::
#                SEALS_FOR_BROWSERS), so it never runs without that check.
# Version: 3.1 - the sealer seals a Fortress mailbox's mail in the browser's
#                format to its browser-held key (key_kind=client,
#                specs/client_custody_mail.md WP7). The deployment names that
#                key only to a relay reporting 3.1 or later (RelayVersion::
#                sealsForBrowsers); an older relay keeps the transport key.
# Version: 3.0 - THE RELAY SERVES ITSELF (specs/relay_without_a_shell.md WP1).
#                A relay is a machine with two listeners, Postfix on 25 and one
#                Go binary on 443, and no other way in. Gone: WireGuard, sshd's
#                drop-in, the tenant shell, tenant Unix accounts, the sudoers
#                rule, tunnel addresses, the 8442 egress binding and smarthost.
#                In their place: `relay-sealer relay-serve` on 443 (Direct by SNI
#                on the mail hostname, the signed /relay/ API on the relay's own
#                identity certificate for the plane); a tenant registry of public
#                keys with no accounts; a root path unit that reacts to what the
#                listener files (merge, tenant changes) and a root timer that
#                collects the privileged half of the health ping. The build takes
#                the user-data arguments, creates the relay identity, adds tenant
#                `main` from the client public key, enables timesyncd, turns on
#                unattended-upgrades' automatic reboot, opens 25 and 443 only,
#                and writes the signed birth report. `--keep-sshd` exists for
#                exactly one thing: a hand run on a box you can watch.
# Version: 2.9 - idempotency pass: a second run changes nothing and restarts nothing.
# Version: 2.5 - the relay serves Joinery Direct on 443 (in-process ACME).
# Version: 2.0 - tenancy-native: a self-hosted relay is a fleet of one.
#
# Usage (the first-boot script runs this out of the fetched bundle):
#   sudo bash provision_relay.sh <mail-hostname> --client-public-key <base64 Ed25519> \
#        [--authserv-id <id>] [--operator-public-key <base64>] [--bundle-sha256 <hex>] \
#        [--run-id <id>] [--keep-sshd]
#   sudo bash provision_relay.sh <mail-hostname> --skeleton-only --operator-public-key <base64> [...]
#
# A tenant is: a spool subdirectory, a fragment drop directory, and a root-owned
# registry entry (public key, domain allowlist, shard-policy limits) under
# /opt/joinery-relay/tenants/<slug>/. No Unix account, no peer, no sudoers rule.
# A self-hosted relay gets tenant `main` (allowlist '*') from the build; a fleet
# shard (--skeleton-only) gets its tenants later through the operator-signed
# tenant routes.
#
# The relay is INBOUND ONLY. There is no smarthost and no tunnel submission.
set -euo pipefail

# --- shared definitions --------------------------------------------------------
RELAY_VERSION="3.26"
RELAY_HOME="/opt/joinery-relay"
SEALER_BIN="${RELAY_HOME}/relay-sealer"
SPOOL_ROOT="/var/spool/joinery-relay"
RELAY_USER="joinery-relay"
TENANTS_DIR="${RELAY_HOME}/tenants"
HOMES_DIR="${RELAY_HOME}/home"
REQUESTS_DIR="${RELAY_HOME}/requests"
VERDICTS_DIR="${RELAY_HOME}/verdicts"
STATUS_DIR="${RELAY_HOME}/status"
IDENTITY_DIR="${RELAY_HOME}/identity"
DIRECT_STATE="${RELAY_HOME}/direct"
DIRECT_ACME="${RELAY_HOME}/acme"
BIRTH_DIR="${RELAY_HOME}/birth"
MAP_DOMAINS="/etc/postfix/joinery-relay-domains"
MAP_RECIPIENTS="/etc/postfix/joinery-recipients"
MAP_TRANSPORT="/etc/postfix/joinery-transport"
MAP_SRS="/etc/postfix/joinery-srs"
MAP_DEFERRED="/etc/postfix/joinery-deferred"
ROUTING_JSON="${RELAY_HOME}/routing.json"
# The hour unattended-upgrades may reboot for a kernel update. Nobody can ask a
# relay to reboot, so it must be allowed to do it itself; senders retry across
# the minute it takes.
AUTO_REBOOT_TIME="04:17"

if [[ "${EUID}" -ne 0 ]]; then
    echo "This script must run as root (installs packages, edits /etc/postfix)." >&2
    echo "Re-run with: sudo bash $0 ..." >&2
    exit 1
fi

# =============================================================================
# Idempotence helpers
# =============================================================================
# Every mutation below goes through one of these, and every service action is
# conditional on a configuration THIS RUN changed - so a second run on a built
# relay changes nothing and restarts nothing.
CHANGED_UNITS=""

mark_changed() {
    case " ${CHANGED_UNITS} " in
        *" $1 "*) ;;
        *) CHANGED_UNITS="${CHANGED_UNITS} $1";;
    esac
}

changed() {
    case " ${CHANGED_UNITS} " in
        *" $1 "*) return 0;;
        *) return 1;;
    esac
}

# write_if_changed <dest> [mode] [owner:group] - content arrives on stdin.
# Returns 0 when it WROTE (the caller marks whatever unit reads the file) and 1
# when the file already matched. USE ONLY AS AN `if` CONDITION: under set -e a
# bare call that found no difference would end the script.
write_if_changed() {
    local dest="$1" mode="${2:-644}" own="${3:-}"
    mkdir -p "$(dirname "${dest}")"
    local tmp; tmp="$(mktemp "${dest}.joinery-XXXXXX")"
    cat > "${tmp}"
    chmod "${mode}" "${tmp}"
    if [[ -n "${own}" ]]; then chown "${own}" "${tmp}"; fi
    if [[ -f "${dest}" ]] && cmp -s "${tmp}" "${dest}"; then
        rm -f "${tmp}"
        # Mode and ownership are asserted even when the content matched: they are
        # part of the desired state, and neither is a reason to restart anything.
        chmod "${mode}" "${dest}"
        if [[ -n "${own}" ]]; then chown "${own}" "${dest}"; fi
        return 1
    fi
    mv -f "${tmp}" "${dest}"
    return 0
}

# postconf_set <parameter> <value> - set it only when the live value differs, so
# a converge that changes no Postfix parameter leaves Postfix alone.
postconf_set() {
    local key="$1" val="$2" cur
    cur="$(postconf -h "${key}" 2>/dev/null || true)"
    if [[ "${cur}" != "${val}" ]]; then
        postconf -e "${key} = ${val}"
        mark_changed postfix
    fi
    return 0
}

# sync_service <unit> [reload|restart] - start it if it is not running, act on it
# only if something it reads changed this run, and otherwise leave it alone.
sync_service() {
    local unit="$1" mode="${2:-restart}" state
    state="$(systemctl is-active "${unit}" 2>/dev/null || true)"
    [[ -n "${state}" ]] || state="unknown"
    if [[ "${state}" != "active" ]]; then
        if systemctl start "${unit}" >/dev/null 2>&1; then
            echo "${unit}: started (was ${state})"
        else
            echo "WARN: ${unit} is ${state} and would not start" >&2
        fi
    elif changed "${unit}"; then
        if [[ "${mode}" == "reload" ]]; then
            systemctl reload "${unit}" >/dev/null 2>&1 \
                || systemctl restart "${unit}" >/dev/null 2>&1 \
                || echo "WARN: ${unit} would not reload" >&2
            echo "${unit}: reloaded (its configuration changed this run)"
        else
            systemctl restart "${unit}" >/dev/null 2>&1 \
                || echo "WARN: ${unit} would not restart" >&2
            echo "${unit}: restarted (its configuration changed this run)"
        fi
    else
        echo "${unit}: unchanged - left running"
    fi
    return 0
}

ufw_allow_once() {
    local rules="$1" spec="$2"
    if grep -qE "^${spec}[[:space:]]+ALLOW" <<< "${rules}"; then
        echo "firewall: ${spec} already allowed"
    else
        ufw allow "${spec}" >/dev/null 2>&1 || true
        echo "firewall: allow ${spec}"
    fi
    return 0
}

# Converge the intended rule set instead of 'ufw --force reset', rule by rule:
# 25 and 443 inbound, and nothing else. The outbound port-25 rule is the
# merge's to set (relay-sealer relay_outbound.go); this leaves it alone. 22 is admitted only by --keep-sshd, and an
# existing 22 rule is REMOVED otherwise, so a box that arrived with SSH open
# does not stay that way once it is a relay.
converge_firewall() {
    if ! command -v ufw >/dev/null 2>&1; then
        echo "firewall: ufw not installed - skipped"
        return 0
    fi
    local verbose rules
    verbose="$(ufw status verbose 2>/dev/null || true)"
    rules="$(ufw status 2>/dev/null || true)"

    if ! grep -q 'deny (incoming)' <<< "${verbose}"; then
        ufw default deny incoming >/dev/null 2>&1 || true
        echo "firewall: default incoming set to deny"
    fi
    if ! grep -q 'allow (outgoing)' <<< "${verbose}"; then
        ufw default allow outgoing >/dev/null 2>&1 || true
        echo "firewall: default outgoing set to allow"
    fi

    ufw_allow_once "${rules}" '25/tcp'
    # 443 is the relay's one API: Joinery Direct for public callers and the
    # signed /relay/ routes for the plane, plus the port its ACME certificate is
    # obtained on (TLS-ALPN-01, in-process).
    ufw_allow_once "${rules}" '443/tcp'
    # 993 and 465: mail programs reaching the deployment's mail gateway through
    # the relay. relay-serve passes their TLS through unopened, and only while
    # the deployment has mail apps on; otherwise it closes the connection.
    ufw_allow_once "${rules}" '993/tcp'
    ufw_allow_once "${rules}" '465/tcp'

    if [[ "${KEEP_SSHD}" -eq 1 ]]; then
        ufw_allow_once "${rules}" '22/tcp'
        echo "firewall: 22/tcp kept open (--keep-sshd: a hand run on a box you can watch)"
    elif grep -qE '^22/tcp[[:space:]]+ALLOW' <<< "${rules}"; then
        ufw delete allow 22/tcp >/dev/null 2>&1 || true
        echo "firewall: 22/tcp rule removed (a relay has no shell)"
    fi
    if grep -qE '^(OpenSSH|22)[[:space:]]+ALLOW' <<< "${rules}"; then
        ufw delete allow OpenSSH >/dev/null 2>&1 || true
    fi

    if grep -qE '^Status:[[:space:]]+active' <<< "${verbose}"; then
        echo "firewall: already active - not re-enabled"
    else
        ufw --force enable >/dev/null 2>&1 || true
        echo "firewall: enabled"
    fi
    return 0
}

# =============================================================================
# Arguments
# =============================================================================

if ! command -v apt-get >/dev/null 2>&1; then
    echo "This installer supports apt-based systems (Debian/Ubuntu) only." >&2
    exit 1
fi

usage() {
    echo "Usage: sudo bash $0 <mail-hostname> --client-public-key <base64> [--authserv-id <id>]" >&2
    echo "         [--operator-public-key <base64>] [--bundle-sha256 <hex>] [--run-id <id>] [--keep-sshd]" >&2
    echo "   or: sudo bash $0 <mail-hostname> --skeleton-only --operator-public-key <base64> [...]" >&2
    exit 1
}

MAIL_HOSTNAME="${1:-}"
if [[ -z "${MAIL_HOSTNAME}" || "${MAIL_HOSTNAME}" != *.* || "${MAIL_HOSTNAME}" == --* ]]; then
    usage
fi
shift

AUTHSERV_ID=""
CLIENT_PUBLIC_KEY=""
OPERATOR_PUBLIC_KEY=""
BUNDLE_SHA256=""
RUN_ID=""
SKELETON_ONLY=0
KEEP_SSHD=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --authserv-id)          AUTHSERV_ID="${2:-}"; shift 2;;
        --client-public-key)    CLIENT_PUBLIC_KEY="${2:-}"; shift 2;;
        --operator-public-key)  OPERATOR_PUBLIC_KEY="${2:-}"; shift 2;;
        --bundle-sha256)        BUNDLE_SHA256="${2:-}"; shift 2;;
        --run-id)               RUN_ID="${2:-}"; shift 2;;
        --skeleton-only)        SKELETON_ONLY=1; shift;;
        --keep-sshd)            KEEP_SSHD=1; shift;;
        *) echo "ERROR: unknown argument $1" >&2; usage;;
    esac
done
[[ -n "${AUTHSERV_ID}" ]] || AUTHSERV_ID="${MAIL_HOSTNAME}"
# rspamd stamps its verdicts under the name Postfix gives it, which is the mail
# hostname (myhostname). A different authserv-id cannot be honoured: the plane
# would trust a name no verdict is ever stamped under.
if [[ "${AUTHSERV_ID,,}" != "${MAIL_HOSTNAME,,}" ]]; then
    echo "ERROR: --authserv-id '${AUTHSERV_ID}' is not the mail hostname '${MAIL_HOSTNAME}'." >&2
    echo "       Verdicts are stamped under the mail hostname; the two must be the same." >&2
    exit 1
fi

# A relay with no tenant key and no skeleton flag is a relay nothing could ever
# talk to. Refuse here, loudly, rather than build a box nobody can reach. This
# is also what stops any older caller that still runs this script with only a
# hostname (the SSH-era provisioner) from producing a relay it cannot speak to.
if [[ "${SKELETON_ONLY}" -eq 0 && -z "${CLIENT_PUBLIC_KEY}" ]]; then
    echo "ERROR: --client-public-key is required (or --skeleton-only for a fleet shard)." >&2
    echo "This relay is reached only through its signed HTTPS API; without the plane's" >&2
    echo "public key it would accept mail nobody could ever pull." >&2
    exit 1
fi
if [[ "${SKELETON_ONLY}" -eq 1 && -z "${OPERATOR_PUBLIC_KEY}" ]]; then
    echo "ERROR: --skeleton-only requires --operator-public-key (tenants are added through the operator routes)." >&2
    exit 1
fi
# --keep-sshd is for a hand run on a box you are watching. A provider first
# boot has no terminal, so a rendered user-data that somehow carried the flag
# is refused rather than leaving a relay with a shell.
if [[ "${KEEP_SSHD}" -eq 1 && ! -t 0 ]]; then
    echo "ERROR: --keep-sshd is refused when not started from a terminal." >&2
    exit 1
fi
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# The sealer arrives PREBUILT. It used to be compiled here, which put a Go
# toolchain on a mail relay, fetched golang.org/x/crypto over the network on
# every provision, burned minutes of CPU, and produced a byte-identical binary
# with a fresh mtime each run — so nothing could tell whether the sealer had
# actually changed. The signed support bundle
# (specs/agent_machine_posture_and_relay_converge.md §4) delivers the binary
# instead, in bin/ beside this script, one file per architecture named by
# `uname -m` (bin/relay-sealer-x86_64, bin/relay-sealer-aarch64). Resolved
# relative to this script, the way its sibling provisioning files already are.
SEALER_MACHINE="$(uname -m)"
SEALER_SRC=""
SEALER_CANDIDATES=()
if [[ -n "${JOINERY_RELAY_SEALER:-}" ]]; then
    SEALER_CANDIDATES+=("${JOINERY_RELAY_SEALER}")
fi
SEALER_CANDIDATES+=("${SCRIPT_DIR}/bin/relay-sealer-${SEALER_MACHINE}")
for candidate in "${SEALER_CANDIDATES[@]}"; do
    if [[ -f "${candidate}" ]]; then
        SEALER_SRC="${candidate}"
        break
    fi
done
if [[ -z "${SEALER_SRC}" ]]; then
    echo "ERROR: no prebuilt relay-sealer binary was delivered with this script." >&2
    echo "This machine is ${SEALER_MACHINE}. Looked for:" >&2
    for candidate in "${SEALER_CANDIDATES[@]}"; do echo "  ${candidate}" >&2; done
    echo "The binary ships in the signed support bundle. To build one by hand:" >&2
    echo "  bash ${SCRIPT_DIR}/relay-sealer/build.sh ${SCRIPT_DIR}/bin/relay-sealer-${SEALER_MACHINE}" >&2
    exit 1
fi
# A source tree, a text placeholder or a truncated download named like the
# binary would fail at the first piece of mail — hours later, as a delivery
# error, on a machine nobody is watching. Refuse it here instead.
if [[ "$(head -c 4 "${SEALER_SRC}" 2>/dev/null | od -An -tx1 | tr -d ' \n')" != "7f454c46" ]]; then
    echo "ERROR: ${SEALER_SRC} is not an ELF executable." >&2
    exit 1
fi
echo "relay-sealer: using prebuilt ${SEALER_SRC}"

export DEBIAN_FRONTEND=noninteractive

# --- 1. install packages -----------------------------------------------------
# No postfix-pgsql (no app DB on the relay), no php, NO redis (rspamd is
# stateless), NO compiler (the sealer arrives prebuilt), NO wireguard and NO
# rsync (the plane pulls over the relay's own HTTPS API). curl is for the
# birth report's transport check only; ca-certificates for ACME and the plane.
PACKAGES=(postfix ufw ca-certificates curl systemd-timesyncd)
MISSING=()
for pkg in "${PACKAGES[@]}"; do
    if dpkg -s "${pkg}" >/dev/null 2>&1; then
        echo "Already installed: ${pkg}"
    else
        MISSING+=("${pkg}")
    fi
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    echo "Installing: ${MISSING[*]}"
    apt-get update -qq
    apt-get install -y "${MISSING[@]}"
else
    echo "All relay packages already installed."
fi
systemctl enable postfix >/dev/null 2>&1 || true

# --- 2. relay user + directories + the sealer -------------------------------
if ! id -u "${RELAY_USER}" >/dev/null 2>&1; then
    useradd --system --user-group --home-dir "${RELAY_HOME}" --shell /usr/sbin/nologin "${RELAY_USER}"
    echo "created system user ${RELAY_USER}"
fi

mkdir -p "${RELAY_HOME}" "${TENANTS_DIR}" "${HOMES_DIR}" "${REQUESTS_DIR}" "${VERDICTS_DIR}" \
    "${STATUS_DIR}" "${DIRECT_STATE}" "${DIRECT_ACME}" "${BIRTH_DIR}"
chown root:"${RELAY_USER}" "${RELAY_HOME}"
chmod 755 "${RELAY_HOME}"
chmod 755 "${TENANTS_DIR}"
# Fragment drops are root's alone now: the listener files a request and root
# writes the fragment where the merge reads it.
chown root:root "${HOMES_DIR}"
chmod 700 "${HOMES_DIR}"
# The privilege split's three directories. requests/: the listener can WRITE
# and nothing but root can read (0730). verdicts/ and status/: root writes,
# the listener reads (0750, files 0640).
chown root:"${RELAY_USER}" "${REQUESTS_DIR}" "${VERDICTS_DIR}" "${STATUS_DIR}"
chmod 730 "${REQUESTS_DIR}"
chmod 750 "${VERDICTS_DIR}" "${STATUS_DIR}"
chown -R "${RELAY_USER}:${RELAY_USER}" "${DIRECT_STATE}" "${DIRECT_ACME}"
chmod 700 "${DIRECT_STATE}" "${DIRECT_ACME}"
chown root:root "${BIRTH_DIR}"
chmod 755 "${BIRTH_DIR}"

# The spool root holds only per-tenant subdirectories (owner joinery-relay,
# mode 0700 - the sealer pipe writes, the listener lists, serves and acks).
mkdir -p "${SPOOL_ROOT}"
chown root:root "${SPOOL_ROOT}"
chmod 755 "${SPOOL_ROOT}"
# Install the prebuilt sealer, and ONLY when its bytes differ. This one binary
# is the Postfix pipe transport, the merge unit, the root applier AND the
# relay API listener, so replacing it needlessly would restart the API.
# Rename rather than overwrite: a running Direct holds the old inode open, and
# writing in place would earn ETXTBSY.
if [[ -f "${SEALER_BIN}" ]] && cmp -s "${SEALER_SRC}" "${SEALER_BIN}"; then
    echo "relay-sealer: ${SEALER_BIN} already current"
else
    cp -f "${SEALER_SRC}" "${SEALER_BIN}.new"
    chown root:root "${SEALER_BIN}.new"
    chmod 755 "${SEALER_BIN}.new"
    mv -f "${SEALER_BIN}.new" "${SEALER_BIN}"
    mark_changed joinery-relay-serve
    echo "relay-sealer: installed ${SEALER_BIN}"
fi

# What built this relay, so the ping can say so and the plane can tell an old
# relay from a current one without guessing from behaviour.
printf '%s' "${RELAY_VERSION}" > "${RELAY_HOME}/version"
chmod 644 "${RELAY_HOME}/version"
if write_if_changed "${RELAY_HOME}/authserv_id" 644 <<< "${AUTHSERV_ID}"; then :; fi
if [[ ! -f "${RELAY_HOME}/built_at" ]]; then
    date -u +%Y-%m-%dT%H:%M:%SZ > "${RELAY_HOME}/built_at"
    chmod 644 "${RELAY_HOME}/built_at"
fi
if [[ -n "${BUNDLE_SHA256}" ]]; then
    printf '%s\n' "${BUNDLE_SHA256}" > "${RELAY_HOME}/bundle_sha256"
    chmod 644 "${RELAY_HOME}/bundle_sha256"
fi
# The operator key answers to the reserved tenant name "operator" on the
# tenant routes. Absent on a self-hosted relay unless the deployment wants one.
if [[ -n "${OPERATOR_PUBLIC_KEY}" ]]; then
    if write_if_changed "${RELAY_HOME}/operator_public_key" 644 <<< "${OPERATOR_PUBLIC_KEY}"; then
        echo "registry: operator public key installed"
    else
        echo "registry: operator public key already current"
    fi
fi

# --- 3. placeholder synced maps (Postfix must start before the first merge) ---
for f in "${MAP_DOMAINS}" "${MAP_RECIPIENTS}" "${MAP_TRANSPORT}" "${MAP_DEFERRED}"; do
    [[ -f "${f}" ]] || : > "${f}"
    if [[ ! -f "${f}.db" || "${f}" -nt "${f}.db" ]]; then
        postmap "${f}"
        echo "postmap: rebuilt ${f}.db"
    fi
done
# The regexp accept map (SRS bounces, handler sub-addresses) needs no postmap; create it empty if absent.
[[ -f "${MAP_SRS}" ]] || : > "${MAP_SRS}"
if [[ ! -f "${ROUTING_JSON}" ]]; then
    printf '{"format":2,"tenants":{},"recipients":{},"domains":{}}\n' > "${ROUTING_JSON}"
fi
chown root:"${RELAY_USER}" "${ROUTING_JSON}"
chmod 640 "${ROUTING_JSON}"


# --- 4. master.cf: the Go sealer pipe transport (assert, self-repairing) ------
# flags=DRh — deliberately NOT 'u' (fold localpart to lowercase): SRS bounce
# addresses carry a case-sensitive hash in the local part, and folding it makes
# every bounce fail validation on the main box. The sealer receives ${recipient}
# ${sender} as argv and the raw message on stdin, and runs as the unprivileged
# relay user. The Go binary reads its paths from JOINERY_RELAY_ROUTING /
# JOINERY_RELAY_SPOOL, which default to the paths configured above; the
# per-tenant spool directory comes from the merged routing map's tenant block.
SEALER_ARGV="argv=${SEALER_BIN} \${recipient} \${sender}"
SEALER_DEF="joinery unix - n n - 5 pipe flags=DRh user=${RELAY_USER} ${SEALER_ARGV}"
existing_joinery="$(postconf -M joinery/unix 2>/dev/null | tr -s ' \t' ' ' | tr -d '\n' || true)"
if [[ -z "${existing_joinery}" ]]; then
    postconf -Me "joinery/unix=${SEALER_DEF}"
    mark_changed postfix
    echo "master.cf: added joinery sealer pipe transport"
elif [[ ( "${existing_joinery}" == *"${SEALER_ARGV} "* || "${existing_joinery}" == *"${SEALER_ARGV}" ) && "${existing_joinery}" == *"flags=DRh "* ]]; then
    echo "master.cf: joinery sealer transport already correct."
else
    postconf -Me "joinery/unix=${SEALER_DEF}"
    mark_changed postfix
    echo "master.cf: repaired stale joinery sealer transport"
fi


# --- 5. main.cf --------------------------------------------------------------
postconf_set "myhostname" "${MAIL_HOSTNAME}"
postconf_set "inet_interfaces" "all"
postconf_set "mydestination" "localhost, localhost.localdomain"

# The relay sends nothing: the merge sets default_transport and relay_transport to
# an error and drops outbound 25 at the firewall (relay-sealer relay_outbound.go).

# Box-level acceptance flood control (anvil). Per-tenant enforcement lives in
# the sealer (spool quota from the tenant's routing block);
# these anvil limits bound what any single CLIENT can push at the shard.
postconf_set "smtpd_client_connection_rate_limit" "120"
postconf_set "smtpd_client_message_rate_limit" "300"

# A message may be as large as the sealer seals (25 MiB). Postfix counts its own
# envelope records in the limit, so what it lets through is always under the
# sealer's cap and an oversized message is refused during the SMTP conversation.
postconf_set "message_size_limit" "26214400"

# Mail is put off (452, the sender tries again) while the disk that holds the
# queue has under 512 MB free: the spool of sealed mail is on that disk too.
postconf_set "queue_minfree" "536870912"

# What one file under /var/mail may hold: mail for a system account, never a
# tenant's, which the sealer takes. It must be at least message_size_limit, or
# Postfix delivers no local mail at all.
postconf_set "mailbox_size_limit" "52428800"

# SMTP smuggling (CVE-2023-51764): a line ending in a bare line feed must never
# end a message, or one message can carry a second with a forged sender. "yes"
# is "normalize" on every Postfix that has it. A Postfix too old to know the
# parameter is left alone.
if [[ -n "$(postconf -dh smtpd_forbid_bare_newline 2>/dev/null)" ]]; then
    postconf_set "smtpd_forbid_bare_newline" "yes"
else
    echo "WARNING: this Postfix has no smtpd_forbid_bare_newline; upgrade Postfix to close SMTP smuggling." >&2
fi

# Loopback only. There is no tunnel and no smarthost: the relay accepts mail
# for its hosted domains from the world and submits nothing for anyone.
postconf_set "mynetworks" "127.0.0.0/8, [::1]/128"

# The relay is authoritative for the hosted domains (merged from tenant
# fragments) and routes each to the sealer pipe. reject_unauth_destination then
# accepts recipients in these and rejects relay attempts for anything else.
# A listed domain stands for itself, not for the names below it: the merge lists
# every name a tenant receives at, its forwarding subdomains included, and a name
# it does not list has no way to the sealer.
postconf_set "parent_domain_matches_subdomains" ""
postconf_set "relay_domains" "hash:${MAP_DOMAINS}"
postconf_set "transport_maps" "hash:${MAP_TRANSPORT}"

# One recipient at a time: flags=D in the sealer's service writes the recipient
# into the message, and Postfix runs no program with that flag for two at once.
# Mail to two people of one domain would wait in the queue and go to neither.
postconf_set "joinery_destination_recipient_limit" "1"

# RBL block — verbatim from install_email.sh — plus SMTP-time recipient
# validation against the merged access map (preserving reject_unmatched: listed
# aliases OK, unmatched under a reject domain REJECTed, no backscatter). Before
# it, the deferral map: a tenant over its spool quota answers 452 until it
# drains, so its mail waits on the sending server.
#
# Only Spamhaus rejects. Zen and DBL are built to be rejected on: low false
# positive, and Zen deliberately excludes the shared outbound ranges every ESP
# sends from. SpamCop and Barracuda list those shared IPs on brief automated
# triggers and de-list hours later, so rejecting on them bounces ordinary mail
# from Mailgun, SendGrid or Google at random — permanently, since a 5xx stops
# the sender retrying. SpamCop says as much itself: use it to score, not to
# refuse. Content scoring is where a weaker signal belongs.
#
# Each list is followed by the answers that mean "listed" (zen 127.0.0.2-11,
# dbl 127.0.1.2-99). A bare list name refuses on ANY answer, and Spamhaus
# answers 127.255.255.x to a resolver it will not serve (a public resolver, or
# one over its quota): every sender would then be refused. With the filter such
# an answer refuses nobody, and the status report says Spamhaus is not
# answering this relay (relay_status.go).
#
# The last word is reject: the merge writes an answer for every domain it lists
# (relay-sealer merge.go, derivePostfixMaps), so an address with none belongs to
# no tenant.
postconf_set "smtpd_recipient_restrictions" "reject_unauth_destination, reject_rbl_client zen.spamhaus.org=127.0.0.[2..11], reject_rhsbl_helo dbl.spamhaus.org=127.0.1.[2..99], reject_rhsbl_sender dbl.spamhaus.org=127.0.1.[2..99], check_recipient_access hash:${MAP_DEFERRED}, check_recipient_access regexp:${MAP_SRS}, check_recipient_access hash:${MAP_RECIPIENTS}, reject"
# No address-extension stripping. Ubuntu's stock main.cf sets recipient_delimiter to +,
# and with it the recipient access map above looks up plain+anything@ as plain@ and
# accepts it, when the answer for an address that is not a mailbox is a refusal at SMTP
# time (a refusal after acceptance is a bounce to a sender who may be forged). A handler
# alias's +tag is accepted by the explicit regexp line in MAP_SRS, which needs no delimiter.
postconf_set "recipient_delimiter" ""
echo "main.cf: relay_domains, transport, recipient validation, RBL, anvil limits set"


# --- 6. rspamd: the one program that checks mail (STATELESS) -------------------
# rspamd strips every Authentication-Results line a message arrives with, so a
# sender cannot smuggle a fake "spf=pass dkim=pass" verdict a tenant box would
# trust, then writes its own SPF, DKIM and DMARC verdicts under the mail
# hostname (AUTHSERV_ID, checked equal to it above) and stamps the X-Spam
# headers. All of it lands inside the sealed raw so each tenant's ingest reads
# it — identical to what a deployment's own box stamps, because both write the
# ONE configuration in rspamd_stateless.sh (spam_learning_in_core.md).
# add_header only; the relay NEVER rejects on content (the reviewable-verdict
# model). The relay sends nothing, so it gets no signing configuration.
#
# STATELESS BY DESIGN (specs/mailbox_relay_shared_fleet.md): static rules only.
# The Bayes classifier and autolearn are OFF and no redis is configured, so no
# statistical state persists on the relay. Learned state on a shared shard
# would be one model trained on every tenant's mail — a cross-tenant privacy
# leak in token form and a poisoning vector. Each tenant learns in its own
# application instead.
#
# It comes from its makers' package source, which ships its security fixes
# (rspamd_install_package, in the shared file). This script runs once in a
# relay's life and nobody can visit it, so the nightly automatic updates of
# section 8 take the later ones, and the source stays listed (RSPAMD_APT_KEEP)
# even when it does not answer now.
# shellcheck source=rspamd_stateless.sh
source "${SCRIPT_DIR}/rspamd_stateless.sh"
RSPAMD_APT_KEEP=1
if ! rspamd_install_package; then
    echo "ERROR: rspamd could not be installed." >&2
    exit 1
fi
mkdir -p /etc/rspamd/local.d
RSPAMD_REBIND=0
for f in "${RSPAMD_STATELESS_FILES[@]}"; do
    if rspamd_stateless_render "${f}" | write_if_changed "/etc/rspamd/local.d/${f}" 644; then
        mark_changed rspamd
        # The milter's listening address: rspamd keeps the old socket open
        # across a reload, so this one change needs a restart.
        [[ "${f}" == "worker-proxy.inc" ]] && RSPAMD_REBIND=1
    fi
done
# override.d, not local.d: these replace rspamd's own values (what counts as a
# local address) where a local.d file would only add to them.
for f in "${RSPAMD_STATELESS_OVERRIDE_FILES[@]}"; do
    if rspamd_stateless_render "${f}" | write_if_changed "/etc/rspamd/override.d/${f}" 644; then
        mark_changed rspamd
    fi
done
# The digest of the two files that ARE the contract, recorded at the moment we
# write them so joinery-ping can report drift without parsing rspamd's config
# format (specs/mailbox_relay_scanner_health.md). World-readable: a tenant's
# forced-command shell computes the comparison, and a hash of our own published
# configuration is not tenant data.
CONTRACT_DIGEST="$(cat /etc/rspamd/local.d/milter_headers.conf /etc/rspamd/local.d/actions.conf \
    | sha256sum | cut -d' ' -f1)"
if write_if_changed "${RELAY_HOME}/contract.sha256" 644 <<< "${CONTRACT_DIGEST}"; then
    echo "content-spam: header contract digest recorded (${RELAY_HOME}/contract.sha256)"
else
    echo "content-spam: header contract digest unchanged"
fi
# No local.d/redis.conf: without a global redis config every redis-backed
# module (statistics, history) stays off — nothing persists.
if [[ -f /etc/rspamd/local.d/redis.conf ]]; then
    rm -f /etc/rspamd/local.d/redis.conf
    mark_changed rspamd
    echo "content-spam: removed a redis config (the relay's rspamd is stateless)"
fi

systemctl enable rspamd >/dev/null 2>&1 || true
# rspamd re-reads its configuration on reload, so a converge that changed a
# local.d file costs no scanning downtime at all. A changed listening address
# is the exception.
if [[ "${RSPAMD_REBIND}" -eq 1 ]]; then
    sync_service rspamd restart
else
    sync_service rspamd reload
fi
echo "content-spam: rspamd milter on 11332 (add-header only, STATELESS - no Bayes/redis)."

# rspamd is Postfix's only milter. A stopped rspamd lets mail through unchecked
# (default action accept) and the status report says so.
postconf_set "milter_default_action" "accept"
postconf_set "smtpd_milters" "inet:localhost:11332"
postconf_set "non_smtpd_milters" ""
echo "main.cf: rspamd is the only milter (11332)"

# A relay built before rspamd checked alone still has opendkim and opendmarc.
# Postfix is told first, while they are still running, so no message is ever
# handed to a program that has gone; the final restart-or-reload of Postfix
# below is too late for that.
if changed postfix && systemctl is-active --quiet postfix 2>/dev/null; then
    systemctl reload postfix >/dev/null 2>&1 || true
fi
# Does nothing while rspamd is not answering: the old programs stay until it is.
mail_checkers_retire_old

# --- 7. relay identity ---------------------------------------------------------
# An Ed25519 key and a self-signed certificate for it, generated once. The plane
# pins its SPKI fingerprint from the signed birth report and connects by IP; it
# is what the WireGuard public key was, with one fewer key. Created here as
# root and handed to the relay user, so the listener and the birth report read
# one identity rather than racing to create two.
IDENTITY_OUT="$("${SEALER_BIN}" identity-init --home "${RELAY_HOME}")"
IDENTITY_FINGERPRINT="$(printf '%s\n' "${IDENTITY_OUT}" | sed -n 's/^IDENTITY_FINGERPRINT=//p')"
chown -R "${RELAY_USER}:${RELAY_USER}" "${IDENTITY_DIR}"
chmod 700 "${IDENTITY_DIR}"
chmod 600 "${IDENTITY_DIR}/identity.key"
IDENTITY_PUBLIC_KEY="$(printf '%s\n' "${IDENTITY_OUT}" | sed -n 's/^IDENTITY_PUBLIC_KEY=//p')"
echo "identity: ${IDENTITY_FINGERPRINT}"

# The identity as people compare it: SHA-256 over the raw public key, its
# first 16 bytes as hex in groups of four. The owner's devices show this code
# when the relay changes and ask the owner to check it; the provider's console
# shows /etc/issue above every login prompt, which this site cannot change.
# Inside the if, a key that does not decode is a "no" (pipefail), not an exit.
if [[ -n "${IDENTITY_PUBLIC_KEY}" ]] \
        && IDENTITY_CODE="$(printf '%s' "${IDENTITY_PUBLIC_KEY}" | base64 -d 2>/dev/null | sha256sum | cut -c1-32 | sed 's/..../& /g; s/ $//')"; then
    ISSUE_BASE="$(grep -v '^Joinery relay identity' /etc/issue 2>/dev/null || true)"
    printf '%s\nJoinery relay identity (as your devices show it): %s\n\n' "${ISSUE_BASE}" "${IDENTITY_CODE}" > /etc/issue
else
    IDENTITY_CODE="unknown"
fi

# --- 7b. tenant main -------------------------------------------------------------
# A self-hosted relay is a fleet of one: tenant `main`, allowlist '*', keyed by
# the plane's relay client identity from the user-data. The same code path the
# operator routes use (relay-sealer tenant-add), so there is one registry layout.
# It runs the merge, which installs the placeholder maps' first real content.
if [[ "${SKELETON_ONLY}" -eq 0 ]]; then
    TENANT_OUT="$("${SEALER_BIN}" tenant-add --slug main --public-key "${CLIENT_PUBLIC_KEY}" --domains '*')" \
        || { echo "ERROR: could not register tenant main: ${TENANT_OUT}" >&2; exit 1; }
    echo "registry: tenant main registered"
else
    echo "registry: skeleton only - no tenant; the operator adds them through the tenant routes"
    # A skeleton still needs a merged (empty) map so Postfix has consistent maps.
    "${SEALER_BIN}" merge-maps >/dev/null || echo "WARN: initial merge reported a problem" >&2
fi

# --- 7c. the listener and root's two reactions ---------------------------------
# relay-serve: one process, the relay user, 443. Direct by SNI on the mail
# hostname (ACME, in-process over TLS-ALPN-01); the signed /relay/ API on the
# identity certificate for everything else. It never gains root: it may write
# its own state, the ACME cache, the spool and the request drop, and nothing
# else on the machine.
if write_if_changed /etc/systemd/system/joinery-relay-serve.service 644 <<SERVEUNIT
[Unit]
Description=Joinery relay API (Direct + the plane's signed routes)
Documentation=https://github.com/getjoinery/joinery/blob/main/public_html/specs/relay_without_a_shell.md
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=${RELAY_USER}
Group=${RELAY_USER}
Environment=JOINERY_RELAY_HOME=${RELAY_HOME}
Environment=JOINERY_RELAY_SPOOL_ROOT=${SPOOL_ROOT}
ExecStart=${SEALER_BIN} relay-serve --hostname ${MAIL_HOSTNAME} \\
    --home ${RELAY_HOME} \\
    --spool ${SPOOL_ROOT} \\
    --cert-cache ${DIRECT_ACME} \\
    --state ${DIRECT_STATE}
Restart=always
RestartSec=5
# Binding 443 as an unprivileged user, and nothing else.
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
ReadWritePaths=${DIRECT_STATE} ${DIRECT_ACME} ${IDENTITY_DIR} ${REQUESTS_DIR} ${SPOOL_ROOT}
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictAddressFamilies=AF_INET AF_INET6
RestrictNamespaces=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes

[Install]
WantedBy=multi-user.target
SERVEUNIT
then
    mark_changed joinery-relay-serve
    mark_changed units
    echo "joinery-relay-serve: unit written"
else
    echo "joinery-relay-serve: unit already correct."
fi

# apply-requests: root reacts to a FILE. The listener drops a validated,
# signature-authenticated request into requests/; this fires, re-validates the
# file (regular, owned by the listener, under the cap, well-formed), performs
# the merge or the tenant change, and leaves a verdict the listener returns to
# the caller. The sudo rule the tenant shell had is this path unit.
if write_if_changed /etc/systemd/system/joinery-relay-apply.path 644 <<APPLYPATH
[Unit]
Description=Joinery relay: react to a filed request

[Path]
PathChanged=${REQUESTS_DIR}
DirectoryNotEmpty=${REQUESTS_DIR}
Unit=joinery-relay-apply.service

[Install]
WantedBy=multi-user.target
APPLYPATH
then
    mark_changed units
    echo "joinery-relay-apply.path: unit written"
fi
if write_if_changed /etc/systemd/system/joinery-relay-apply.service 644 <<APPLYUNIT
[Unit]
Description=Joinery relay: apply filed requests (merge, tenant changes)
# Each request starts this unit two or three times (the file written, renamed,
# removed), so a handful of requests seconds apart is past systemd's default
# of five starts in ten seconds. Past it the path unit fails for good
# (unit-start-limit-hit) and no request is applied again until a reboot.
StartLimitIntervalSec=0

[Service]
Type=oneshot
Environment=JOINERY_RELAY_HOME=${RELAY_HOME}
Environment=JOINERY_RELAY_SPOOL_ROOT=${SPOOL_ROOT}
Environment=JOINERY_RELAY_USER=${RELAY_USER}
ExecStart=${SEALER_BIN} apply-requests
APPLYUNIT
then
    mark_changed units
    echo "joinery-relay-apply.service: unit written"
fi

# collect-status: root reacts to a TIMER. Every thirty seconds it gathers the
# privileged half of the ping (unit state, firewall, journal excerpt, Postfix
# counts, reboot_required) into status/, which the listener merges with what
# it measures itself. Root never runs anything because a request asked.
if write_if_changed /etc/systemd/system/joinery-relay-collect.timer 644 <<COLLECTTIMER
[Unit]
Description=Joinery relay: collect privileged health facts

[Timer]
OnBootSec=20s
OnUnitActiveSec=30s
AccuracySec=5s
Unit=joinery-relay-collect.service

[Install]
WantedBy=timers.target
COLLECTTIMER
then
    mark_changed units
    echo "joinery-relay-collect.timer: unit written"
fi
if write_if_changed /etc/systemd/system/joinery-relay-collect.service 644 <<COLLECTUNIT
[Unit]
Description=Joinery relay: collect privileged health facts (one pass)

[Service]
Type=oneshot
Environment=JOINERY_RELAY_HOME=${RELAY_HOME}
Environment=JOINERY_RELAY_SPOOL_ROOT=${SPOOL_ROOT}
Environment=JOINERY_RELAY_USER=${RELAY_USER}
ExecStart=${SEALER_BIN} collect-status
COLLECTUNIT
then
    mark_changed units
    echo "joinery-relay-collect.service: unit written"
fi

if changed units; then
    systemctl daemon-reload >/dev/null 2>&1 || true
fi
systemctl enable joinery-relay-serve joinery-relay-apply.path joinery-relay-collect.timer >/dev/null 2>&1 || true
sync_service joinery-relay-serve restart
sync_service joinery-relay-apply.path restart
sync_service joinery-relay-collect.timer restart
# One collector pass now, so the birth report and the first ping have facts.
systemctl start joinery-relay-collect.service >/dev/null 2>&1 || true
echo "relay API: listening on 443 for ${MAIL_HOSTNAME} (Direct by SNI; /relay/ on the identity certificate)"

# --- 8. hardening ------------------------------------------------------------
# Unattended security upgrades, and the reboot nobody can request: the relay
# installs its own security updates and reboots at a fixed hour when a kernel
# needs it. Senders retry across the minute; the ping reports reboot_required
# in between.
if ! dpkg -s unattended-upgrades >/dev/null 2>&1; then
    apt-get install -y unattended-upgrades
fi
AUTO_UPGRADES=/etc/apt/apt.conf.d/20auto-upgrades
if [[ -f "${AUTO_UPGRADES}" ]] \
   && grep -qE '^APT::Periodic::Update-Package-Lists[[:space:]]+"1";' "${AUTO_UPGRADES}" \
   && grep -qE '^APT::Periodic::Unattended-Upgrade[[:space:]]+"1";' "${AUTO_UPGRADES}"; then
    echo "unattended-upgrades: already configured - left alone"
else
    dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null 2>&1 || true
    echo "unattended-upgrades: configured"
fi
if write_if_changed /etc/apt/apt.conf.d/52joinery-relay-reboot 644 <<REBOOTCONF
// joinery-managed - a relay has no shell, so it reboots itself for a kernel
// update at a fixed hour. specs/relay_without_a_shell.md.
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "${AUTO_REBOOT_TIME}";
REBOOTCONF
then
    echo "unattended-upgrades: automatic reboot at ${AUTO_REBOOT_TIME} enabled"
fi

# A synchronized clock: the API refuses stale and future timestamps, so the
# relay must know the time.
systemctl enable systemd-timesyncd >/dev/null 2>&1 || true
systemctl start systemd-timesyncd >/dev/null 2>&1 || true
timedatectl set-ntp true >/dev/null 2>&1 || true
echo "clock: systemd-timesyncd enabled"

# Default-deny firewall: SMTP in, HTTPS in, nothing else (22 only for --keep-sshd).
converge_firewall

# --- 9. validate + restart Postfix -------------------------------------------
if postfix check; then
    # 'postfix reload' re-reads main.cf AND master.cf, so a converge that changed
    # a parameter costs no accept downtime — and one that changed nothing does
    # nothing at all.
    sync_service postfix reload
    echo "Postfix configuration validated."
else
    echo "WARNING: 'postfix check' reported problems - NOT restarting. Review above." >&2
    exit 1
fi

# --- 10. the birth report and what a plane needs --------------------------------
# Signed by the identity key over the canonical body, written here for the
# console and for the first-boot script to post once sshd is gone. The plane
# believes it only after dialling the provider's address with the fingerprint
# pinned, so nothing here is a secret.
if [[ -n "${RUN_ID}" ]]; then
    "${SEALER_BIN}" birth-report --home "${RELAY_HOME}" --run-id "${RUN_ID}" --out "${BIRTH_DIR}/report.json" \
        || echo "WARN: the birth report could not be written" >&2
fi
PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1)"
[[ -n "${PUBLIC_IP}" ]] || PUBLIC_IP="unknown"
echo
echo "================= HARDENED RELAY READY ================="
echo "RELAY_READY"
echo "  Mail hostname     : ${MAIL_HOSTNAME}"
echo "  Authserv-id       : ${AUTHSERV_ID}"
echo "  Relay public IP   : ${PUBLIC_IP}"
echo "  Identity pin      : ${IDENTITY_FINGERPRINT}"
echo "  Identity (as your devices show it): ${IDENTITY_CODE}"
echo "  Relay API         : https://${PUBLIC_IP}/relay/ (signed; pinned identity)"
echo "  Joinery Direct    : https://${MAIL_HOSTNAME}:443 (SRV target for relay-fronted tenants)"
echo "  Tenants           : $(find "${TENANTS_DIR}" -mindepth 1 -maxdepth 1 -type d | wc -l)"
echo "  Shell             : $([[ "${KEEP_SSHD}" -eq 1 ]] && echo 'KEPT (--keep-sshd, hand run)' || echo 'none - the first-boot script removes sshd')"
echo
echo "Next:"
echo "  1. Point the MX + A records for each hosted domain at ${PUBLIC_IP}."
echo "  2. Set the relay's PTR record to ${MAIL_HOSTNAME} at your VPS provider."
echo "  3. For Joinery Direct, publish each tenant's capability record LAST -"
echo "     _joinery._tcp -> ${MAIL_HOSTNAME}:443 - once this relay answers there."
echo "========================================================"
