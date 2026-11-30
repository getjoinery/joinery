#!/usr/bin/env bash
#
# relay_first_boot.sh - the user-data a relay is born from.
#
# specs/relay_without_a_shell.md § Birth; served by the server rollout core
# (specs/server_rollouts.md). The plane renders this TEMPLATE (the
# double-underscore placeholders below) into the provider's first-boot user-data; the provider
# runs it once, as root, on a fresh image. It fetches the release's support
# bundle from the plane over the plane's own TLS, refuses a sha256 mismatch,
# runs provision_relay.sh out of it, removes sshd, installs the unjoined agent
# and the bundle's host converger (the hourly security check and the package
# fixes we build ahead of Ubuntu), and posts the signed birth report with the
# one-time run token. It logs to the provider console and nowhere else.
#
# The user-data carries only public keys, the bundle's hash, the plane's URL
# and a run token that is single-use, bound to the run, expires with the boot
# timeout and is erased with the run's other credentials. Nothing in it outlives
# the boot.
#
# HAND RUN (the WP1 proof, on a box you can watch): render the placeholders by
# hand and run it from a terminal with --keep-sshd, which keeps sshd and port 22
# so the box is not locked. The flag is refused when stdin is not a terminal,
# so a rendered user-data can never carry it into a provider boot.
#
#   sed -e 's#__PLANE__#https://dev.example#' -e 's#__RUN_ID__#17#' ... relay_first_boot.sh > /root/first_boot.sh
#   bash /root/first_boot.sh --keep-sshd
#
# Version: 2.1 - the report is retried over about ten minutes, each answer logged, and a boot whose report is never
#                accepted posts its log to /rollout/failed; the log is read for that with bad bytes replaced
# Version: 2.0 - a server rollout payload (specs/server_rollouts.md WP2): the bundle, the agent kit and the
#                report go to /api/v1/rollout/*, the run token rides in X-Joinery-Rollout-Token from a
#                root-only header file (never on a command line), the report is written by the sealer and
#                posted with curl, and a boot that stops posts the end of its log to /rollout/failed
# Version: 1.3 - after sshd is gone, the unjoined Joinery agent from the agent kit the plane pins by hash
#                (AGENT_SHA256), then the support bundle through it, which installs the host converger: the
#                hourly security check and our early package fixes (specs/security_fixes_on_relay_and_dns.md
#                WP4). Its code changes only with a relay update (RQ1). No kit, or a failure: a warning, and a
#                relay with no agent, as before
# Version: 1.2 - the bootstrap cleanup refuses an empty path (${BOOTSTRAP:?}).
# Version: 1.1 - placeholders fall back to UDF environment variables, so one template
#                serves both rendered user-data and the StackScript fallback
set -euo pipefail

# Rendered user-data bakes the values in; a StackScript leaves the placeholders
# and supplies the same names as UDF environment variables. Either way an
# unrendered, unset value is refused below.
PLANE="${PLANE:-__PLANE__}"
RUN_ID="${RUN_ID:-__RUN_ID__}"
RUN_TOKEN="${RUN_TOKEN:-__RUN_TOKEN__}"
BUNDLE_SHA256="${BUNDLE_SHA256:-__BUNDLE_SHA256__}"
MAIL_HOSTNAME="${MAIL_HOSTNAME:-__MAIL_HOSTNAME__}"
AUTHSERV_ID="${AUTHSERV_ID:-__AUTHSERV_ID__}"
CLIENT_PUBLIC_KEY="${CLIENT_PUBLIC_KEY:-__CLIENT_PUBLIC_KEY__}"
OPERATOR_PUBLIC_KEY="${OPERATOR_PUBLIC_KEY:-__OPERATOR_PUBLIC_KEY__}"
SKELETON_ONLY="${SKELETON_ONLY:-__SKELETON_ONLY__}"
AGENT_SHA256="${AGENT_SHA256:-__AGENT_SHA256__}"

RELAY_HOME="/opt/joinery-relay"
BOOTSTRAP="${RELAY_HOME}/bootstrap"
BUNDLE_PATH_IN_TREE="public_html/plugins/mailbox/provisioning/provision_relay.sh"

KEEP_SSHD=0
for arg in "$@"; do
    case "${arg}" in
        --keep-sshd) KEEP_SSHD=1;;
        *) echo "first-boot: unknown argument ${arg}" >&2; exit 2;;
    esac
done
if [[ "${KEEP_SSHD}" -eq 1 && ! -t 0 ]]; then
    echo "first-boot: --keep-sshd is refused when not started from a terminal" >&2
    exit 2
fi
if [[ "${EUID}" -ne 0 ]]; then
    echo "first-boot: must run as root" >&2
    exit 1
fi

say() { echo "first-boot: $*"; }

# Everything this boot says goes to the console and to a log, whose end is
# posted to the plane if the boot stops (below).
LOG="/var/log/joinery-first-boot.log"
touch "${LOG}" && chmod 600 "${LOG}"
exec > >(tee -a "${LOG}") 2>&1

# A placeholder that was not rendered is a template, not a relay.
for v in PLANE RUN_ID RUN_TOKEN BUNDLE_SHA256 MAIL_HOSTNAME; do
    if [[ "${!v}" == __*__ || -z "${!v}" ]]; then
        say "ERROR: ${v} was not rendered"; exit 1
    fi
done
[[ "${AUTHSERV_ID}" == __*__ ]] && AUTHSERV_ID="${MAIL_HOSTNAME}"
[[ "${CLIENT_PUBLIC_KEY}" == __*__ ]] && CLIENT_PUBLIC_KEY=""
[[ "${OPERATOR_PUBLIC_KEY}" == __*__ ]] && OPERATOR_PUBLIC_KEY=""
[[ "${SKELETON_ONLY}" == "1" ]] || SKELETON_ONLY=0
[[ "${AGENT_SHA256}" =~ ^[0-9a-f]{64}$ ]] || AGENT_SHA256=""
if [[ ! "${BUNDLE_SHA256}" =~ ^[0-9a-f]{64}$ ]]; then
    say "ERROR: bundle_sha256 is not a sha256"; exit 1
fi

say "relay first boot for ${MAIL_HOSTNAME} (run ${RUN_ID}, plane ${PLANE})"
export DEBIAN_FRONTEND=noninteractive

# --- 1. what the fetch needs -------------------------------------------------------
if ! command -v curl >/dev/null 2>&1 || ! dpkg -s ca-certificates >/dev/null 2>&1; then
    apt-get update -qq
    apt-get install -y curl ca-certificates
fi

# --- 2. fetch the bundle the run was created against ------------------------------
mkdir -p "${BOOTSTRAP}"
chmod 700 "${BOOTSTRAP}"
# The token lives in a root-only header file that curl reads (-H @file), so it
# never appears on a command line.
HEADER_FILE="${BOOTSTRAP}/rollout_header"
umask 077
printf 'X-Joinery-Rollout-Token: %s\n' "${RUN_TOKEN}" > "${HEADER_FILE}"
umask 022
RUN_TOKEN=""

# A boot that stops tells the plane, with the end of its log, so the run fails
# with the reason instead of waiting out its window. Best effort.
report_failure() {
    local code=$?
    trap - ERR EXIT
    [[ "${code}" -eq 0 ]] && return 0
    [[ -f "${HEADER_FILE}" ]] || return 0
    command -v python3 >/dev/null 2>&1 || return 0
    tail -c 16384 "${LOG}" | python3 -c 'import json,sys; sys.stdin.reconfigure(errors="replace"); print(json.dumps({"run_id": sys.argv[1], "log": sys.stdin.read()}))' "${RUN_ID}" \
        | curl -fsS --max-time 30 -H @"${HEADER_FILE}" -H 'Content-Type: application/json' --data-binary @- \
            "${PLANE%/}/api/v1/rollout/failed" >/dev/null 2>&1 || true
    rm -rf "${BOOTSTRAP:?}"
    exit "${code}"
}
trap report_failure EXIT

BUNDLE="${BOOTSTRAP}/support_bundle.tar.gz"
say "fetching the bundle (${BUNDLE_SHA256})"
if ! curl -fsS --retry 8 --retry-delay 10 --retry-all-errors --max-time 300 \
        -H @"${HEADER_FILE}" \
        -o "${BUNDLE}" \
        "${PLANE%/}/api/v1/rollout/bundle?run=${RUN_ID}&sha256=${BUNDLE_SHA256}"; then
    say "ERROR: could not fetch the bundle from the plane"; exit 1
fi
GOT="$(sha256sum "${BUNDLE}" | cut -d' ' -f1)"
if [[ "${GOT}" != "${BUNDLE_SHA256}" ]]; then
    say "ERROR: bundle sha256 mismatch (got ${GOT}); refusing to run it"
    rm -f "${BUNDLE}"
    exit 1
fi
say "bundle verified"

mkdir -p "${BOOTSTRAP}/bundle"
tar -xzf "${BUNDLE}" -C "${BOOTSTRAP}/bundle"
SCRIPT="${BOOTSTRAP}/bundle/${BUNDLE_PATH_IN_TREE}"
if [[ ! -f "${SCRIPT}" ]]; then
    say "ERROR: the bundle carries no ${BUNDLE_PATH_IN_TREE}"; exit 1
fi

# --- 3. build ----------------------------------------------------------------------
ARGS=("${MAIL_HOSTNAME}" --authserv-id "${AUTHSERV_ID}" --bundle-sha256 "${BUNDLE_SHA256}" --run-id "${RUN_ID}")
if [[ "${SKELETON_ONLY}" -eq 1 ]]; then
    ARGS+=(--skeleton-only)
else
    ARGS+=(--client-public-key "${CLIENT_PUBLIC_KEY}")
fi
[[ -n "${OPERATOR_PUBLIC_KEY}" ]] && ARGS+=(--operator-public-key "${OPERATOR_PUBLIC_KEY}")
[[ "${KEEP_SSHD}" -eq 1 ]] && ARGS+=(--keep-sshd)
say "running provision_relay.sh"
bash "${SCRIPT}" "${ARGS[@]}"

# --- 4. no shell -------------------------------------------------------------------
if [[ "${KEEP_SSHD}" -eq 1 ]]; then
    say "sshd KEPT (--keep-sshd): this is a hand run, not a relay anyone should keep"
else
    say "removing sshd"
    systemctl disable --now ssh.socket ssh.service sshd.service >/dev/null 2>&1 || true
    apt-get purge -y openssh-server >/dev/null 2>&1 || true
    rm -rf /root/.ssh /etc/ssh/sshd_config /etc/ssh/sshd_config.d
    # The provider's own account keys, if the image planted any, go with it.
    find /home -maxdepth 3 -name authorized_keys -exec rm -f {} + 2>/dev/null || true
fi

# --- 4a. the unjoined agent ---------------------------------------------------------
# After sshd is gone, so the host converger finds nothing for fail2ban to watch.
# The kit is the plane's own release's agent artifact, pinned by the hash in
# this user-data; the agent then checks the bundle's signature and its place in
# the public log before installing it, and the bundle's host converger runs
# every minute from then on. Nothing here is fatal: a relay with no agent is a
# relay as it was before.
if [[ -n "${AGENT_SHA256}" ]]; then
    KIT="${BOOTSTRAP}/agent_kit.tar.gz"
    say "fetching the agent kit (${AGENT_SHA256})"
    if curl -fsS --retry 8 --retry-delay 10 --retry-all-errors --max-time 300 \
            -H @"${HEADER_FILE}" -o "${KIT}" \
            "${PLANE%/}/api/v1/rollout/agent?run=${RUN_ID}&sha256=${AGENT_SHA256}" \
            && [[ "$(sha256sum "${KIT}" | cut -d' ' -f1)" == "${AGENT_SHA256}" ]]; then
        mkdir -p "${BOOTSTRAP}/agent_dist"
        tar -xzf "${KIT}" -C "${BOOTSTRAP}/agent_dist" --no-same-owner || say "WARN: the agent kit could not be unpacked"
        INSTALL_AGENT="${BOOTSTRAP}/bundle/maintenance_scripts/install_tools/install_agent.sh"
        if [[ ! -f "${INSTALL_AGENT}" ]]; then
            say "WARN: the bundle carries no install_agent.sh; the relay has no agent"
        elif ! bash "${INSTALL_AGENT}" --siteless --dist-dir="${BOOTSTRAP}/agent_dist"; then
            say "WARN: the agent did not install; the relay has no agent"
        elif joinery-agent bundle install "${BUNDLE}" --statement="${BOOTSTRAP}/agent_dist/RELEASE_STATEMENT" \
                && systemctl is-active --quiet joinery-host-converger.timer; then
            say "agent and support bundle installed; the hourly security check runs here"
        else
            say "WARN: the support bundle or its host converger did not install; see above"
        fi
    else
        say "WARN: the agent kit could not be fetched or did not match its hash; the relay has no agent"
    fi
fi

# --- 5. tell the plane -------------------------------------------------------------
# The sealer signs the report with the relay's identity and writes it; curl
# posts it with the token from the header file. Retried over about ten
# minutes: the plane may be mid-request, or refuse for now something that
# clears (the address list not landing yet). Each answer goes to the log.
REPORT="${RELAY_HOME}/birth/report.json"
say "signing the birth report"
"${RELAY_HOME}/relay-sealer" birth-report --home "${RELAY_HOME}" --run-id "${RUN_ID}" --out "${REPORT}"
say "posting the birth report"
posted=0
attempt=0
for wait in 10 20 30 60 60 120 120 180 0; do
    attempt=$((attempt + 1))
    if curl -sS --fail-with-body --max-time 60 -H @"${HEADER_FILE}" -H 'Content-Type: application/json' \
            --data-binary @"${REPORT}" "${PLANE%/}/api/v1/rollout/born"; then
        posted=1
        break
    fi
    echo
    [[ "${wait}" -gt 0 ]] || break
    say "birth report attempt ${attempt} was not accepted; trying again in ${wait}s"
    sleep "${wait}"
done

# --- 6. nothing of the boot outlives it -------------------------------------------
if [[ "${posted}" -ne 1 ]]; then
    # The EXIT trap posts the end of this log, with the plane's last answer,
    # to /rollout/failed, so the run fails now with the reason.
    say "FIRST_BOOT_BUILT_BUT_UNREPORTED - the plane did not accept the birth report; see ${REPORT}"
    exit 1
fi
trap - EXIT
rm -rf "${BOOTSTRAP:?}"
say "FIRST_BOOT_DONE"
exit 0
