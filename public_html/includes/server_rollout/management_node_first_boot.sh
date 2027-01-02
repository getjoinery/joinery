#!/usr/bin/env bash
#
# management_node_first_boot.sh - the first boot of a management node: a Joinery
# site with Server Manager, on its own server (specs/server_rollouts.md D7).
#
# The server rollout core renders this TEMPLATE (the double-underscore
# placeholders) and hands it to a server it created, or to a server its owner
# brought (brought_server.sh runs it). It fetches the release the site that
# started it checked and pinned by hash, fetches the first admin password once
# from the site that started it (GET /api/v1/rollout/secret, under the run
# token), installs with linode_stackscript.sh (bundle management_node, the
# password marked as shown so the node asks for a new one at first sign-in),
# and reports in. A boot that stops posts the end of its log to
# /api/v1/rollout/failed.
#
# Nothing in it outlives the run: the run token is single-use and expires, and
# the password is fetched, used and not written down by this script.
#
# Version: 1.5 - the release is unpacked as root's own files, whatever owners and modes the archive names
# Version: 1.4 - the site's database is asked as the site's own user (_site_db.sh of the release it installed)
# Version: 1.3 - the release is the one the starting site checked: its hash, or nothing is unpacked
# Version: 1.2 - Server Manager is active when plg_active is 1 (it is a number); runuser, not sudo; a database
#                that cannot be asked is its own reason (reviewer2 Z8)
# Version: 1.1 - a site whose Server Manager did not install (or is not active) stops before reporting, with the
#                reason (reviewer2 Z1)
# Version: 1.0
set -euo pipefail

PLANE="${PLANE:-__PLANE__}"
RUN_ID="${RUN_ID:-__RUN_ID__}"
RUN_TOKEN="${RUN_TOKEN:-__RUN_TOKEN__}"
DOMAIN="${DOMAIN:-__DOMAIN__}"
ADMIN_EMAIL="${ADMIN_EMAIL:-__ADMIN_EMAIL__}"
RELEASE_URL="${RELEASE_URL:-__RELEASE_URL__}"
RELEASE_SHA256="${RELEASE_SHA256:-__RELEASE_SHA256__}"

WORKDIR="/opt/joinery-install"
BOOT="/root/joinery-rollout-boot"
LOG="/var/log/joinery-first-boot.log"

say() { echo "first-boot: $*"; }

# --- MANAGEMENT_NODE_CHECK (a test runs this function on its own) -------------------------
# Is the site under $1 (default /var/www/html) a management node? Prints why not,
# or nothing. The installer goes on when the bundle fails (a site with no plugins
# is still a site), so this reads what it recorded, then asks the site's own
# database whether Server Manager is on (plg_active is 1 when it is).
# It asks as the site's own database user, through the installed release's helper;
# MANAGEMENT_NODE_PSQL names another command to ask with (a test hands in its own).
management_node_problem() {
    local root="${1:-/var/www/html}" services site answer rc ask
    services="$(ls "${root}"/*/config/install_services.txt 2>/dev/null | head -n1 || true)"
    if [[ -n "${services}" ]] && grep -q '^plugins=failed' "${services}"; then
        echo "Server Manager did not install: $(sed -n 's/^plugins=failed: *//p' "${services}" | head -n1)"
        return 0
    fi
    site="$(ls -d "${root}"/*/public_html 2>/dev/null | head -n1 || true)"
    site="${site%/public_html}"
    site="${site##*/}"
    if [[ -z "${site}" ]]; then
        echo "no site was installed under ${root}"
        return 0
    fi
    ask="SELECT plg_active FROM plg_plugins WHERE plg_name = 'server_manager'"
    if [[ -n "${MANAGEMENT_NODE_PSQL:-}" ]]; then
        answer="$(${MANAGEMENT_NODE_PSQL} -d "${site}" -tAc "${ask}" 2>/dev/null)" && rc=0 || rc=$?
    else
        # shellcheck source=/dev/null
        answer="$(. "${root}/${site}/maintenance_scripts/install_tools/_site_db.sh" \
            && site_psql "${root}/${site}/config/Globalvars_site.php" -tAc "${ask}" 2>/dev/null)" && rc=0 || rc=$?
    fi
    if [[ "${rc}" -ne 0 ]]; then
        echo "could not ask the site's database (${site}) whether Server Manager is active"
        return 0
    fi
    case "$(printf '%s' "${answer}" | tr -d '[:space:]')" in
        1) ;;
        '') echo "the site ${site} was installed, but Server Manager is not installed on it";;
        *) echo "the site ${site} was installed, but Server Manager is not active on it";;
    esac
}
# --- END MANAGEMENT_NODE_CHECK ---------------------------------------------------------

[[ "${EUID}" -eq 0 ]] || { echo "first-boot: must run as root" >&2; exit 1; }
for v in PLANE RUN_ID RUN_TOKEN DOMAIN ADMIN_EMAIL RELEASE_URL RELEASE_SHA256; do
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

say "management node first boot for ${DOMAIN} (run ${RUN_ID}, site ${PLANE})"
export DEBIAN_FRONTEND=noninteractive
if ! command -v curl >/dev/null 2>&1 || ! command -v python3 >/dev/null 2>&1; then
    apt-get update -qq
    apt-get install -y -qq curl ca-certificates tar python3
fi

# --- the first admin password, once ---------------------------------------------------
say "fetching the first admin password"
ADMIN_PASSWORD="$(curl -fsS --retry 5 --retry-delay 5 --retry-all-errors --max-time 30 -H @"${HEADER_FILE}" \
    "${PLANE%/}/api/v1/rollout/secret?run=${RUN_ID}" \
    | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["secret"])')"
[[ -n "${ADMIN_PASSWORD}" ]] || { say "ERROR: no admin password was handed over"; exit 1; }

# --- the release ------------------------------------------------------------------------
say "fetching the release"
curl -sfL --retry 5 --retry-delay 10 --retry-all-errors --speed-limit 1024 --speed-time 30 --max-time 900 -o "${BOOT}/release.tar.gz" "${RELEASE_URL}"
echo "${RELEASE_SHA256}  ${BOOT}/release.tar.gz" | sha256sum -c --quiet - \
    || { say "ERROR: the release is not the one the site that started this checked (sha256 mismatch)"; exit 1; }
rm -rf "${WORKDIR:?}"
mkdir -p "${WORKDIR}"
tar xzf "${BOOT}/release.tar.gz" -C "${WORKDIR}" --no-same-owner --no-same-permissions --no-overwrite-dir
rm -f "${BOOT}/release.tar.gz"
HANDOFF="${WORKDIR}/maintenance_scripts/install_tools/linode_stackscript.sh"
[[ -f "${HANDOFF}" ]] || { say "ERROR: the release carries no linode_stackscript.sh"; exit 1; }

# --- the install ------------------------------------------------------------------------
# The password goes in through the environment, never a command line. It was
# generated by the site that started this and shown to its owner once, so the
# new node asks for a new one at first sign-in.
say "installing Joinery with Server Manager"
JOINERY_ADMIN_PASSWORD="${ADMIN_PASSWORD}" JOINERY_ADMIN_PASSWORD_SHOWN=1 JOINERY_ADMIN_EMAIL="${ADMIN_EMAIL}" \
    JOINERY_DOMAIN="${DOMAIN}" JOINERY_INSTALL_BUNDLE="management_node" bash "${HANDOFF}"
ADMIN_PASSWORD=""

# A site with no Server Manager is not a management node: stop with the
# reason, which the EXIT trap posts to the site that started this.
problem="$(management_node_problem)"
if [[ -n "${problem}" ]]; then
    say "ERROR: ${problem}"
    exit 1
fi

# --- tell the site ----------------------------------------------------------------------
PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") print $(i + 1)}' | head -n1)"
[[ -n "${PUBLIC_IP}" ]] || PUBLIC_IP="$(curl -4 -fsS --max-time 10 https://api.ipify.org || true)"
say "reporting in from ${PUBLIC_IP}"
posted=0
for wait in 10 20 30 60 60 120 0; do
    if curl -sS --fail-with-body --max-time 60 -H @"${HEADER_FILE}" -H 'Content-Type: application/json' \
            --data-binary "{\"report\":{\"run_id\":\"${RUN_ID}\",\"public_ip\":\"${PUBLIC_IP}\",\"domain\":\"${DOMAIN}\"},\"signature\":\"\"}" \
            "${PLANE%/}/api/v1/rollout/born"; then
        posted=1
        break
    fi
    echo
    [[ "${wait}" -gt 0 ]] || break
    sleep "${wait}"
done
if [[ "${posted}" -ne 1 ]]; then
    say "INSTALLED_BUT_UNREPORTED - the site did not accept the report"
    exit 1
fi
trap - EXIT
rm -rf "${BOOT:?}"
say "FIRST_BOOT_DONE"
exit 0
