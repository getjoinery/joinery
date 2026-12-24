#!/usr/bin/env bash
#
# restart_container.sh - restart one of this host's Joinery containers, and say
# what its state was before and after, as ONE JSON object on stdout.
#
# Version: 1.5 - the site's agent is held between two jobs before the restart (site_agent_hold,
#                _site_run_spec.sh), so no job it had just been handed is lost with it
# Version: 1.4 - the host's outbound limits are put back at once (joinery-limits): a restart gives the
#                site a new bridge with none, and the timer took up to five minutes
# Version: 1.3 - a container being replaced (recreate_site.sh's mark, /etc/joinery/sites/{site}/replacing,
#                under an hour old) is refused: a restart in the middle of the swap would start the old
#                container again (specs/multi_tenant_host_hardening.md D9).
# Version: 1.2 - the engine is the one this host's sites run on (_site_engine.sh): Docker, or the
#                site container engine (specs/site_container_engine.md WP3).
# Version: 1.1 - a container held stopped by hold_container (/etc/joinery/sites/{site}/held) is
#                refused: the old container of a switch-over stays stopped.
# Version: 1.0 - the restart_container operate word of
#                specs/agent_recipes_and_vocabulary.md (First words). A
#                container is not a systemd unit, and service_health needs a
#                repair for one. The agent runs this file with one argv element
#                it has already validated against the site-name pattern.
#
# THE CONTRACT, which tests/integration/restart_container_gate.sh pins:
#
#   - ONE argument, and it must name a container on THIS host's own list: a
#     container whose name is its SITENAME, the shape install.sh creates
#     (docker run --name "$SITENAME" -e SITENAME=...). Any other container on
#     the machine — a database, a proxy, something the operator runs — is
#     refused, whatever it is called.
#   - A container held stopped (hold_container.sh) is refused, and nothing
#     changes.
#   - It restarts, and only restarts: no stop without a start, no rm, no
#     pull. docker restart keeps the container, its writable layer and its
#     volumes. What it runs inside the container is the hold alone: the site's
#     agent is given five seconds to end its job, and a container that does
#     not answer 35. This is a repair, so it goes ahead either way;
#     agent_job_cut_off says when it ended a job.
#   - The object is ALL this prints when it has run, stderr included: the agent
#     keeps both as one output, which its recipe and the management node read
#     as one JSON object.
#   - Every key is ALWAYS present. A state this run cannot read is the string
#     unknown; the exit code is 0 whenever the object was printed.
#   - Only compiled facts are printed, reduced to a safe character set.
#
# Runs on: a container host (Docker, or the site container engine).

set -u
export LC_ALL=C

CMD_TIMEOUT=20          # seconds per inspect
RESTART_TIMEOUT=120     # a restart waits up to the container's own stop timeout first

run() { timeout "$CMD_TIMEOUT" "$@" 2>/dev/null; }
json_safe() {
    local s="${1//[^A-Za-z0-9._@:-]/}"
    printf '"%s"' "${s:0:64}"
}

NAME="${1:-}"
if [[ ! "$NAME" =~ ^[a-z0-9][a-z0-9_-]{0,49}$ ]]; then
    printf 'restart_container: %s is not a container this node will restart\n' "${NAME:0:64}" >&2
    exit 2
fi
refuse() {
    printf 'restart_container: %s\n' "$1" >&2
    exit 2
}
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[[ -f "$HERE/../install_tools/_site_run_spec.sh" ]] || refuse "there is no install_tools/_site_run_spec.sh beside this script's tree; nothing was restarted"
. "$HERE/../install_tools/_site_run_spec.sh"
ENGINE="$(site_engine_bin)" || refuse "this machine's container engine could not be named; nothing was restarted"
command -v "$ENGINE" >/dev/null 2>&1 || refuse "this machine has no ${ENGINE}"

# The host's own list: every container, running or not, whose name is its
# SITENAME. The name alone proves nothing; the environment install.sh gave it
# is what makes it ours.
own_container() {
    local c site
    for c in $(run "$ENGINE" ps -a --format '{{.Names}}'); do
        [[ "$c" == "$1" ]] || continue
        site="$(run "$ENGINE" inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$c" | awk -F= '$1=="SITENAME" {print $2; exit}')"
        [[ "$site" == "$c" ]] && return 0
    done
    return 1
}

# A container recreate_site.sh is replacing: between its stop and its new
# container's first answer it is down on purpose. A mark over an hour old is a
# replacement that was killed, and is not obeyed.
REPLACING="${RESTART_CONTAINER_ETC:-/etc}/joinery/sites/${NAME}/replacing"
if [[ -f "$REPLACING" && -n "$(find "$REPLACING" -mmin -60 2>/dev/null)" ]]; then
    printf 'restart_container: %s is being replaced (recreate_site); it comes back on its own\n' "$NAME" >&2
    exit 2
fi

if ! own_container "$NAME"; then
    printf 'restart_container: %s is not a container this node will restart\n' "$NAME" >&2
    exit 2
fi

# A container hold_container stopped stays stopped until hold_container starts
# it: the old container of a switch-over, kept until it is removed.
if [[ -f "${RESTART_CONTAINER_ETC:-/etc}/joinery/sites/${NAME}/held" ]]; then
    printf 'restart_container: %s is held stopped (hold_container); start it with hold_container\n' "$NAME" >&2
    exit 2
fi

state_object() {
    local state health
    state="$(run "$ENGINE" inspect -f '{{.State.Status}}' "$NAME")"
    health="$(run "$ENGINE" inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$NAME")"
    printf '{"state":%s,"health":%s}' "$(json_safe "${state:-unknown}")" "$(json_safe "${health:-unknown}")"
}

BEFORE="$(state_object)"
RESTARTED=false
AT_WORK=false; CUT_OFF=false
site_agent_hold "$NAME" 5
[[ $? -eq 2 ]] && AT_WORK=true
if timeout "$RESTART_TIMEOUT" "$ENGINE" restart "$NAME" >/dev/null 2>&1; then
    RESTARTED=true; CUT_OFF="$AT_WORK"
    # The restart made the site's bridge anew, without its limits. The host's
    # unit puts them back; where it fails its timer runs within five minutes.
    if [[ -f "${RESTART_CONTAINER_ETC:-/etc}/systemd/system/joinery-limits.service" ]]; then
        timeout 30 systemctl start joinery-limits.service >/dev/null 2>&1 || true
    fi
else
    site_agent_release "$NAME"
fi
AFTER="$(state_object)"

printf '{'
printf '"container":%s,' "$(json_safe "$NAME")"
printf '"before":%s,' "$BEFORE"
printf '"restarted":%s,' "$RESTARTED"
printf '"after":%s,' "$AFTER"
printf '"agent_job_cut_off":%s' "$CUT_OFF"
printf '}\n'
exit 0
