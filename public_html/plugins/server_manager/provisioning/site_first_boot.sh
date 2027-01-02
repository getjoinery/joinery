#!/usr/bin/env bash
#
# site_first_boot.sh - the first boot of a server this management node makes
# for a site: a fresh site, a bare Docker host (a Starter host among them), or
# a dormant copy of another node's site (specs/server_rollouts.md D9).
#
# The server rollout core renders this TEMPLATE (the double-underscore
# placeholders) into the provider's first-boot data. The provider runs it once,
# as root, on a fresh image. It fetches the release this management node
# pinned by hash, fetches the site's first admin password once from the
# management node (GET /api/v1/rollout/secret, under the run token) when the
# site is to have one, runs install.sh with the site's options, makes sure
# root cannot sign in over SSH with a password, and reports in. A boot that
# stops posts the end of its log to /api/v1/rollout/failed. The whole log
# stays on the server, at /var/log/joinery-first-boot.log, for the console.
#
# Nothing in it outlives the run: the run token is single-use and expires,
# the admin password is fetched once and handed to the installer through its
# environment, and the root keys it may install are public keys.
#
# Version: 1.4 - the release is unpacked as root's own files, whatever owners and modes the archive names
# Version: 1.3 - a release download that goes silent is started again
# Version: 1.2
set -euo pipefail

PLANE="${PLANE:-__PLANE__}"
RUN_ID="${RUN_ID:-__RUN_ID__}"
RUN_TOKEN="${RUN_TOKEN:-__RUN_TOKEN__}"
# fresh | bare | copy, and docker | bare-metal
MODE="${MODE:-__MODE__}"
SHAPE="${SHAPE:-__SHAPE__}"
SITENAME="${SITENAME:-__SITENAME__}"
DOMAIN="${DOMAIN:-__DOMAIN__}"
PORT="${PORT:-__PORT__}"
# The name the machine's own agent asks to join as.
HOST_AGENT_NAME="${HOST_AGENT_NAME:-__HOST_AGENT_NAME__}"
# Where the site's agents ask to join, and where it takes its release and upgrades.
MANAGEMENT_NODE="${MANAGEMENT_NODE:-__MANAGEMENT_NODE__}"
STREAM_URL="${STREAM_URL:-__STREAM_URL__}"
RELEASE_URL="${RELEASE_URL:-__RELEASE_URL__}"
RELEASE_SHA256="${RELEASE_SHA256:-__RELEASE_SHA256__}"
# The site's admin account (none for a bare host or a copy).
ADMIN_EMAIL="${ADMIN_EMAIL:-__ADMIN_EMAIL__}"
ADMIN_FIRST_NAME="${ADMIN_FIRST_NAME:-__ADMIN_FIRST_NAME__}"
ADMIN_LAST_NAME="${ADMIN_LAST_NAME:-__ADMIN_LAST_NAME__}"
ADMIN_TIMEZONE="${ADMIN_TIMEZONE:-__ADMIN_TIMEZONE__}"
# 1: fetch the account's first password from the management node.
ADMIN_PASSWORD_FETCH="${ADMIN_PASSWORD_FETCH:-__ADMIN_PASSWORD_FETCH__}"
# Options, each 1 or empty.
ENCRYPTED_DATA_ROOT="${ENCRYPTED_DATA_ROOT:-__ENCRYPTED_DATA_ROOT__}"
STARTER_HOST="${STARTER_HOST:-__STARTER_HOST__}"
NO_MAIL_SERVER="${NO_MAIL_SERVER:-__NO_MAIL_SERVER__}"
NO_MANAGER_BACKUPS="${NO_MANAGER_BACKUPS:-__NO_MANAGER_BACKUPS__}"
# Values, each empty when not given.
RECOVERY_PUBLIC_KEY="${RECOVERY_PUBLIC_KEY:-__RECOVERY_PUBLIC_KEY__}"
SERVICES_URL="${SERVICES_URL:-__SERVICES_URL__}"
MAIL_HOSTNAME="${MAIL_HOSTNAME:-__MAIL_HOSTNAME__}"
COPY_OF="${COPY_OF:-__COPY_OF__}"
COPY_OF_KEY="${COPY_OF_KEY:-__COPY_OF_KEY__}"
# install.sh's outbound options, as --name=value words with no spaces in them.
OUTBOUND_FLAGS="${OUTBOUND_FLAGS:-__OUTBOUND_FLAGS__}"
# Public keys root keeps SSH login by, base64 of one key per line.
ROOT_KEYS="${ROOT_KEYS:-__ROOT_KEYS__}"

INSTALL_DIR="/opt/joinery-install/rollout-${RUN_ID}"
BOOT="/root/joinery-rollout-boot"
LOG="/var/log/joinery-first-boot.log"
SSHD_DROPIN="/etc/ssh/sshd_config.d/00-joinery-agent-managed.conf"

say() { echo "first-boot: $*"; }

[[ "${EUID}" -eq 0 ]] || { echo "first-boot: must run as root" >&2; exit 1; }
for v in PLANE RUN_ID RUN_TOKEN MODE SHAPE SITENAME HOST_AGENT_NAME MANAGEMENT_NODE STREAM_URL RELEASE_URL RELEASE_SHA256; do
    if [[ "${!v}" == __*__ || -z "${!v}" ]]; then
        echo "first-boot: ERROR: ${v} was not rendered" >&2; exit 1
    fi
done

touch "${LOG}" && chmod 600 "${LOG}"
exec > >(tee -a "${LOG}") 2>&1

mkdir -p "${BOOT}"
chmod 700 "${BOOT}"
HEADER_FILE="${BOOT}/rollout_header"
umask 077
printf 'X-Joinery-Rollout-Token: %s\n' "${RUN_TOKEN}" > "${HEADER_FILE}"
umask 022
RUN_TOKEN=""

report_failure() {
    local code=$?
    trap - EXIT
    [[ "${code}" -eq 0 ]] && return 0
    if [[ -f "${HEADER_FILE}" ]] && command -v python3 >/dev/null 2>&1; then
        tail -c 16384 "${LOG}" | python3 -c 'import json,sys; sys.stdin.reconfigure(errors="replace"); print(json.dumps({"run_id": sys.argv[1], "log": sys.stdin.read()}))' "${RUN_ID}" \
            | curl -fsS --max-time 30 -H @"${HEADER_FILE}" -H 'Content-Type: application/json' --data-binary @- \
                "${PLANE%/}/api/v1/rollout/failed" >/dev/null 2>&1 || true
    fi
    rm -rf "${BOOT:?}"
    exit "${code}"
}
trap report_failure EXIT

say "site first boot: ${MODE} ${SHAPE} ${SITENAME} ${DOMAIN} (run ${RUN_ID}, management node ${PLANE})"
export DEBIAN_FRONTEND=noninteractive
if ! command -v curl >/dev/null 2>&1 || ! command -v python3 >/dev/null 2>&1; then
    apt-get update -qq
    apt-get install -y -qq curl ca-certificates tar python3
fi

# --- root's SSH keys, when the install was given some ----------------------------------
# Installed before the installer runs; root then keeps key login and never
# password login (the drop-in below). The order matters: install.sh turns SSH
# login off for every account unless it finds these keys and that drop-in
# reading prohibit-password already in place (its ssh_login_kept).
if [[ -n "${ROOT_KEYS}" ]]; then
    say "installing root's SSH keys"
    install -d -m 700 /root/.ssh
    touch /root/.ssh/authorized_keys
    chmod 600 /root/.ssh/authorized_keys
    printf '%s' "${ROOT_KEYS}" | base64 -d | while IFS= read -r k || [[ -n "${k}" ]]; do
        [[ -n "${k}" ]] || continue
        grep -qxF -- "${k}" /root/.ssh/authorized_keys || printf '%s\n' "${k}" >> /root/.ssh/authorized_keys
    done
fi

# --- root over SSH: keys only, or not at all -------------------------------------------
# Closed before anything else runs, so a boot that stops early never leaves
# the image's password login open. Nobody holds root's password, so the
# provider's console signs root in only after a reset there; SSH never takes one. Written first in sort
# order, since sshd takes the first value it reads, and whatever installer
# version runs (a copy's older one leaves root login as it found it). Checked
# again before the server reports in.
say "closing root SSH password login"
LOGIN="no"
[[ -z "${ROOT_KEYS}" ]] || LOGIN="prohibit-password"
install -d -m 755 /etc/ssh/sshd_config.d
printf '%s\n' '# Written by the first boot of this server. It is reached through its Joinery agent;' \
    '# nothing signs in over SSH with a password.' \
    'PasswordAuthentication no' 'KbdInteractiveAuthentication no' "PermitRootLogin ${LOGIN}" 'MaxAuthTries 3' > "${SSHD_DROPIN}"
if command -v sshd >/dev/null 2>&1; then
    sshd -t
    systemctl reload ssh 2>/dev/null || systemctl restart ssh 2>/dev/null || true
fi

# --- the release, pinned by hash -------------------------------------------------------
say "fetching the release"
curl -sfL --retry 5 --retry-delay 10 --retry-all-errors --speed-limit 1024 --speed-time 30 --max-time 900 \
    -o "${BOOT}/release.tar.gz" "${RELEASE_URL}"
echo "${RELEASE_SHA256}  ${BOOT}/release.tar.gz" | sha256sum -c --quiet - \
    || { say "ERROR: the release is not the one the management node pinned (sha256 mismatch)"; exit 1; }
# Kept on the server, outside /tmp: the certificate timer may run its
# setup_ssl.sh from here until the host agent's bundle lands.
rm -rf "${INSTALL_DIR:?}"
mkdir -p "${INSTALL_DIR}"
tar xzf "${BOOT}/release.tar.gz" -C "${INSTALL_DIR}" --no-same-owner --no-same-permissions --no-overwrite-dir
rm -f "${BOOT}/release.tar.gz"
TOOLS="${INSTALL_DIR}/maintenance_scripts/install_tools"
[[ -f "${TOOLS}/install.sh" ]] || { say "ERROR: the release carries no install.sh"; exit 1; }
chmod +x "${TOOLS}"/*.sh
cd "${TOOLS}"
say "RELEASE_EXTRACTED"

# --- the first admin password, once ---------------------------------------------------
# Handed to install.sh through its environment, never a command line. It was
# made by the management node and shown to the site's owner once, so the site
# asks for a new one at first sign-in.
if [[ "${ADMIN_PASSWORD_FETCH}" == "1" ]]; then
    say "fetching the first admin password"
    JOINERY_ADMIN_PASSWORD="$(curl -fsS --retry 5 --retry-delay 5 --retry-all-errors --max-time 30 -H @"${HEADER_FILE}" \
        "${PLANE%/}/api/v1/rollout/secret?run=${RUN_ID}" \
        | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["secret"])')"
    [[ -n "${JOINERY_ADMIN_PASSWORD}" ]] || { say "ERROR: no admin password was handed over"; exit 1; }
    export JOINERY_ADMIN_PASSWORD
    export JOINERY_ADMIN_PASSWORD_SHOWN=1
fi

# --- the install -----------------------------------------------------------------------
# install.sh turns SSH login off for every account, unless root was given keys
# above: then root keeps key login and nothing else signs in.
read -r -a OUTBOUND <<< "${OUTBOUND_FLAGS}"
ENCRYPTED=()
if [[ "${ENCRYPTED_DATA_ROOT}" == "1" ]]; then
    [[ -n "${RECOVERY_PUBLIC_KEY}" ]] || { say "ERROR: an encrypted data root needs its recovery public key"; exit 1; }
    ENCRYPTED=(--encrypted-data-root "--recovery-public-key=${RECOVERY_PUBLIC_KEY}")
fi
ADMIN=()
if [[ -n "${ADMIN_EMAIL}" ]]; then
    ADMIN=("--admin-email=${ADMIN_EMAIL}")
    [[ -z "${ADMIN_FIRST_NAME}" ]] || ADMIN+=("--admin-first-name=${ADMIN_FIRST_NAME}")
    [[ -z "${ADMIN_LAST_NAME}" ]] || ADMIN+=("--admin-last-name=${ADMIN_LAST_NAME}")
    [[ -z "${ADMIN_TIMEZONE}" ]] || ADMIN+=("--admin-timezone=${ADMIN_TIMEZONE}")
fi

if [[ "${SHAPE}" == "docker" ]]; then
    # Docker and the siteless host agent, which asks to join as HOST_AGENT_NAME.
    # A bare host is exactly this; a Starter host adds the site container
    # engine and the walls between its sites.
    STARTER=()
    [[ "${STARTER_HOST}" != "1" ]] || STARTER=(--site-engine --multi-tenant)
    say "installing Docker and the host agent"
    ./install.sh -y -q docker "--management-node=${MANAGEMENT_NODE}" "--node-name=${HOST_AGENT_NAME}" \
        "${OUTBOUND[@]}" "${ENCRYPTED[@]}" "${STARTER[@]}"
    if [[ "${MODE}" != "bare" ]]; then
        # No --no-ssl: install.sh writes the proxy vhost, tries for a
        # certificate, and arms the host's retry timer when DNS is not here
        # yet. `-` generates the container's own database password.
        # --upgrade-server keeps the site on this management node's release
        # stream, so its agent trusts the key that stream is signed with.
        say "installing the site in a container"
        ./install.sh -y -q site --docker "${SITENAME}" - "${DOMAIN}" "${PORT}" \
            --enable-agent "--management-node=${MANAGEMENT_NODE}" "--upgrade-server=${STREAM_URL}" "${ADMIN[@]}"
    fi
else
    NO_MAIL=()
    [[ "${NO_MAIL_SERVER}" != "1" ]] || NO_MAIL=(--no-mail-server)
    SITE_EXTRA=()
    [[ "${NO_MANAGER_BACKUPS}" != "1" ]] || SITE_EXTRA+=(--no-manager-backups)
    [[ -z "${SERVICES_URL}" ]] || SITE_EXTRA+=("--services-url=${SERVICES_URL}")
    [[ -n "${NO_MAIL_SERVER}" || -z "${MAIL_HOSTNAME}" ]] || SITE_EXTRA+=("--mail-hostname=${MAIL_HOSTNAME}")
    if [[ "${MODE}" == "copy" ]]; then
        [[ -n "${COPY_OF}" && -n "${COPY_OF_KEY}" ]] || { say "ERROR: a copy needs its source's node and agent key"; exit 1; }
        SITE_EXTRA+=(--dormant "--copy-of=${COPY_OF}" "--copy-of-key=${COPY_OF_KEY}")
    fi
    # An install.sh that signs root in to PostgreSQL by peer needs no postgres
    # password; an older one (a copy at its source's older release) is handed
    # a generated one where it expects it.
    PWF=()
    if ! grep -q "peer map=joinery_admin" install.sh; then
        POSTGRES_PASSWORD="$(openssl rand -base64 18 | tr -d '/+=' | head -c 24)"
        [[ -n "${POSTGRES_PASSWORD}" ]] || { say "ERROR: could not generate a postgres password"; exit 1; }
        ( umask 077; printf '%s\n' "${POSTGRES_PASSWORD}" > /root/.joinery_postgres_password )
        export POSTGRES_PASSWORD
        PWF=(--password-file=/root/.joinery_postgres_password)
    fi
    say "setting up the server"
    ./install.sh -y -q server "${OUTBOUND[@]}" "${ENCRYPTED[@]}" "${NO_MAIL[@]}"
    say "installing the site"
    ./install.sh -y -q site --bare-metal "${SITENAME}" "${PWF[@]}" "${DOMAIN}" \
        --enable-agent "--management-node=${MANAGEMENT_NODE}" "--upgrade-server=${STREAM_URL}" \
        "${ADMIN[@]}" "${NO_MAIL[@]}" "${SITE_EXTRA[@]}"
fi
unset JOINERY_ADMIN_PASSWORD
say "INSTALL_SUCCESS"

# --- root over SSH: still keys only, or not at all ------------------------------------
# Checked again now the installer has run, before the server reports in.
if command -v sshd >/dev/null 2>&1; then
    systemctl reload ssh 2>/dev/null || systemctl restart ssh 2>/dev/null || true
    cfg="$(sshd -T 2>/dev/null || true)"
    want="no"
    [[ "${LOGIN}" == "no" ]] || want="(without|prohibit)-password"
    if ! grep -qi '^passwordauthentication no' <<<"${cfg}" || ! grep -qiE "^permitrootlogin ${want}\$" <<<"${cfg}"; then
        say "ERROR: sshd still accepts a password, or root login is not ${LOGIN}"
        grep -iE '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin) ' <<<"${cfg}" || true
        exit 1
    fi
    # Root was given keys: no DenyUsers line may refuse them.
    if [[ "${LOGIN}" != "no" ]] && grep -qi '^denyusers ' <<<"${cfg}"; then
        say "ERROR: root was given SSH keys, and sshd refuses accounts by a DenyUsers line"
        grep -i '^denyusers ' <<<"${cfg}" || true
        exit 1
    fi
fi

# --- tell the management node ---------------------------------------------------------
# The lines the installer printed its agents' keys and the container's port
# on: the management node reads the keys from them to let the agents in. An
# install that printed none (an agent slow to make its key) is still an
# install; only the automatic admission of that agent is lost.
PUBLIC_IP="$( { ip -4 route get 1.1.1.1 2>/dev/null || true; } | awk '{for (i = 1; i < NF; i++) if ($i == "src") print $(i + 1)}' | head -n1)"
[[ -n "${PUBLIC_IP}" ]] || PUBLIC_IP="$(curl -4 -fsS --max-time 10 https://api.ipify.org || true)"
REPORT="$(sed 's/\x1b\[[0-9;]*m//g' "${LOG}" | tr -d '\r' \
    | { grep -E 'adopt this machine as|Key fingerprint:|^SITE_AGENT_KEY=|CONTAINER_PORT=' || true; } | tail -c 4096 \
    | python3 -c 'import json,sys; sys.stdin.reconfigure(errors="replace"); print(json.dumps({"report": {"run_id": sys.argv[1], "public_ip": sys.argv[2], "domain": sys.argv[3], "install_lines": sys.stdin.read()}, "signature": ""}))' \
        "${RUN_ID}" "${PUBLIC_IP}" "${DOMAIN}")"
say "reporting in from ${PUBLIC_IP}"
posted=0
for wait in 10 20 30 60 60 120 120 180 0; do
    if printf '%s' "${REPORT}" | curl -sS --fail-with-body --max-time 60 -H @"${HEADER_FILE}" -H 'Content-Type: application/json' \
            --data-binary @- "${PLANE%/}/api/v1/rollout/born"; then
        posted=1
        break
    fi
    echo
    [[ "${wait}" -gt 0 ]] || break
    sleep "${wait}"
done
if [[ "${posted}" -ne 1 ]]; then
    say "INSTALLED_BUT_UNREPORTED - the management node did not accept the report"
    exit 1
fi
trap - EXIT
rm -rf "${BOOT:?}"
say "FIRST_BOOT_DONE"
exit 0
