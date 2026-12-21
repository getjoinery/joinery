#!/usr/bin/env bash
#
# php_sandbox.sh - what the php_sandbox_status and php_sandbox agent words
# carry: the state of the PHP service's fence and of start-up binding
# (host_housekeeping.sh sections 12 and 13), and the machine's off switch
# for both, as one JSON object on stdout.
#
# Usage: bash php_sandbox.sh status
#        bash php_sandbox.sh off     keep both off this machine: writes
#                                    /etc/joinery/php-sandbox.off, then converges
#        bash php_sandbox.sh on      remove the off switch and the marks a failed
#                                    proof left, then converge, which tries again
#
# on and off run host_housekeeping.sh through the host runner, the one place
# that writes or removes the fence; this script writes no settings file.
# On a developer box "on" does not ask for the fence: that is
# /etc/joinery/php-sandbox.on, a choice made on the machine.
#
# The answer:
#   {"read":true,"action":"status|on|off","state":"fenced|not_fenced|none",
#    "reason":"...","binding":"startup|any_page|none","binding_reason":"...",
#    "off_switch":true|false,
#    "failed":null|{"release":"...","reason":"..."},
#    "binding_failed":null|{"release":"...","reason":"..."},
#    "silent":["site",...],"binding_silent":["site",...],
#    "php_started":EPOCH|0,
#    "refusals":[{"site":"name","count":N,"capped":true|false},...],
#    "refusals_sites_capped":true|false,
#    "converge":null|{"rc":N,"lines":["...",...]}}
# refusals counts the "Read-only file system" lines in each site's error log
# since the PHP service last started: something PHP tried to write that the
# fence refused. Only the count leaves; no log line does.
#
# Fixtures: JOINERY_PHP_SANDBOX_ROOT stands in for / and runs no converge.
#
# Version: 1.1 - refusals are counted by one pipeline a log, and a count that met a cap says so; a machine
#   with no site says the switch waits for a site's run
# Version: 1.0 - the php_sandbox words (specs/php_service_sandbox.md D8, WP6)
#
set -u
export LC_ALL=C

ACTION="${1:-}"
if [[ $# -ne 1 || ! "${ACTION}" =~ ^(status|on|off)$ ]]; then
    printf '{"read":false,"reason":"usage: php_sandbox.sh status|on|off"}\n'
    exit 2
fi

ROOT="${JOINERY_PHP_SANDBOX_ROOT:-}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RUNNER="${SCRIPT_DIR}/../install_tools/_plugin_installers_start.sh"
LIB="${ROOT}/var/lib/joinery"
OFF="${ROOT}/etc/joinery/php-sandbox.off"

if [[ -z "${ROOT}" && "$(id -u)" != 0 ]]; then
    printf '{"read":false,"reason":"must run as root"}\n'
    exit 1
fi

# Text for a JSON string: a safe set only, capped.
plain() {  # TEXT [MAX]
    local t="${1//[^A-Za-z0-9 .,:;()\/_=-]/}"
    printf '%s' "${t:0:${2:-200}}"
}
first_line() { [[ -f "$1" && ! -L "$1" ]] && head -n 1 "$1" 2>/dev/null; }

in_container() {
    [[ -z "${ROOT}" ]] || return 1
    [[ -f /.dockerenv || -f /run/.containerenv ]] && return 0
    command -v systemd-detect-virt >/dev/null 2>&1 && systemd-detect-virt --container --quiet 2>/dev/null
}

# A failure mark: null, or its release and reason.
mark_json() {  # FILE
    if [[ -f "$1" && ! -L "$1" ]]; then
        printf '{"release":"%s","reason":"%s"}' "$(plain "$(first_line "$1")" 20)" "$(plain "$(sed -n '2p' "$1" 2>/dev/null)")"
    else
        printf 'null'
    fi
}

# A list of silent sites: names only, ten at most.
names_json() {  # FILE
    local out="" name n=0
    if [[ -f "$1" && ! -L "$1" ]]; then
        while read -r name; do
            [[ "${name}" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$ ]] || continue
            out+="${out:+,}\"${name}\""
            n=$((n + 1))
            [[ "${n}" -lt 10 ]] || break
        done < "$1"
    fi
    printf '[%s]' "${out}"
}

# When the newest-started PHP-FPM service last started, as an epoch; 0 unknown.
php_started() {
    local unit t best=0
    if [[ -n "${ROOT}" ]]; then
        first_line "${ROOT}/php_started" | tr -cd '0-9'
        return 0
    fi
    for unit in /etc/php/*/fpm; do
        [[ -d "${unit}" ]] || continue
        unit="php$(basename "$(dirname "${unit}")")-fpm"
        t="$(systemctl show -p ActiveEnterTimestamp --value "${unit}" 2>/dev/null)"
        [[ -n "${t}" ]] || continue
        t="$(date -d "${t}" +%s 2>/dev/null)" || continue
        [[ "${t}" -gt "${best}" ]] && best="${t}"
    done
    printf '%s' "${best}"
}

# Per site: how many "Read-only file system" lines its error log gained since
# PHP started. The log's lines open "[Sun Dec 20 21:39:12.073398 2026]". Only
# the last 5000 such lines of a log are dated, and twenty sites at most; a
# count that met a cap says so. One pipeline a log, whatever its size: the
# log is the web user's to write, and a site the fence is hurting writes
# thousands of these.
REFUSAL_LINES=5000
REFUSAL_SITES=20
SITES_CAPPED=false
refusals_json() {  # SINCE
    local since="$1" site log name out="" count matched capped n=0
    for site in "${ROOT}"/var/www/html/*/; do
        site="${site%/}"
        name="$(basename "${site}")"
        [[ "${name}" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$ && ! -L "${site}" ]] || continue
        log="${site}/logs/error.log"
        [[ -f "${log}" && ! -L "${log}" ]] || continue
        if [[ "${n}" -ge "${REFUSAL_SITES}" ]]; then
            SITES_CAPPED=true
            break
        fi
        matched="$(grep -a -c 'Read-only file system' "${log}" 2>/dev/null)"
        capped=false
        [[ "${matched:-0}" -gt "${REFUSAL_LINES}" ]] && capped=true
        # "[Sun Dec 20 21:39:12.073398 2026] ..." -> "Dec 20 21:39:12 2026"
        count="$(grep -a 'Read-only file system' "${log}" 2>/dev/null | tail -n "${REFUSAL_LINES}" \
            | sed -n -E 's/^\[[A-Za-z]{3} ([A-Za-z]{3} +[0-9]{1,2} [0-9:]{8})(\.[0-9]+)? ([0-9]{4})\].*/\1 \3/p' \
            | date -f - +%s 2>/dev/null | awk -v since="${since}" '$1 + 0 >= since { n++ } END { print n + 0 }')"
        out+="${out:+,}{\"site\":\"${name}\",\"count\":${count:-0},\"capped\":${capped}}"
        n=$((n + 1))
    done
    printf '[%s]' "${out}"
}

# The change, and the converge that carries it out.
CONVERGE="null"
note=""
if [[ "${ACTION}" != status ]]; then
    if in_container; then
        printf '{"read":false,"reason":"a container has no PHP fence: it is the host systemd service that is fenced"}\n'
        exit 1
    fi
    mkdir -p "$(dirname "${OFF}")"
    if [[ "${ACTION}" == off ]]; then
        : > "${OFF}"
    else
        rm -f -- "${OFF:?}" "${LIB:?}/php-sandbox.failed" "${LIB:?}/php-ffi-preload.failed"
    fi
    if [[ -n "${ROOT}" ]]; then
        CONVERGE='{"rc":0,"lines":["fixture: no converge is run"]}'
    else
        if [[ -f "${SCRIPT_DIR}/../../config/Globalvars_site.php" ]]; then
            out="$(bash "${RUNNER}" --only=host_housekeeping.sh 2>&1)"; rc=$?
        else
            out="$(bash "${RUNNER}" --machine 2>&1)"; rc=$?
            # A machine's run does not touch the fence: it is written and
            # removed by a site's run.
            note="no site beside this script: the switch takes effect at the next run of a site on this machine"
        fi
        lines="${note:+\"${note}\"}"
        while IFS= read -r line; do
            lines+="${lines:+,}\"$(plain "${line}" 300)\""
        done < <(grep -a -i -E 'fence|binds|start-up binding|proof' <<< "${out}" | grep -a -v ' took [0-9.]*s$' | tail -n 12)
        CONVERGE="$(printf '{"rc":%d,"lines":[%s]}' "${rc}" "${lines}")"
    fi
fi

# The state, read from what housekeeping left.
state="not_fenced"; binding="any_page"; any=0
for d in "${ROOT}"/etc/php/*/fpm; do
    [[ -d "${d}" ]] && any=1
done
if in_container || [[ "${any}" == 0 ]]; then
    state="none"; binding="none"
else
    for f in "${ROOT}"/etc/systemd/system/php*-fpm.service.d/joinery-sandbox.conf; do
        [[ -f "${f}" ]] && state="fenced"
    done
    for f in "${ROOT}"/etc/php/*/fpm/conf.d/99-joinery-ffi.ini; do
        [[ -f "${f}" ]] && binding="startup"
    done
fi
reason=""; binding_reason=""
[[ "${state}" == not_fenced ]] && reason="$(plain "$(first_line "${LIB}/php-sandbox.why")")"
[[ "${binding}" == any_page ]] && binding_reason="$(plain "$(first_line "${LIB}/php-ffi-preload.why")")"
started="$(php_started)"; started="${started:-0}"
refusals="[]"
if [[ "${state}" == fenced && "${started}" -gt 0 ]]; then
    refusals="$(refusals_json "${started}")"
    # The cap on sites is found in a subshell; count the folders again here.
    [[ "$(grep -o '"site"' <<< "${refusals}" | wc -l)" -ge "${REFUSAL_SITES}" ]] \
        && [[ "$(find "${ROOT}/var/www/html" -mindepth 3 -maxdepth 3 -path '*/logs/error.log' -type f 2>/dev/null | wc -l)" -gt "${REFUSAL_SITES}" ]] \
        && SITES_CAPPED=true
fi

printf '{"read":true,"action":"%s","state":"%s","reason":"%s","binding":"%s","binding_reason":"%s","off_switch":%s,"failed":%s,"binding_failed":%s,"silent":%s,"binding_silent":%s,"php_started":%d,"refusals":%s,"refusals_sites_capped":%s,"converge":%s}\n' \
    "${ACTION}" "${state}" "${reason}" "${binding}" "${binding_reason}" \
    "$([[ -e "${OFF}" ]] && echo true || echo false)" \
    "$(mark_json "${LIB}/php-sandbox.failed")" "$(mark_json "${LIB}/php-ffi-preload.failed")" \
    "$(names_json "${LIB}/php-sandbox.silent")" "$(names_json "${LIB}/php-ffi-preload.silent")" \
    "${started}" "${refusals}" "${SITES_CAPPED}" "${CONVERGE}"
