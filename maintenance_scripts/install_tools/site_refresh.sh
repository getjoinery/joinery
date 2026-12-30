#!/usr/bin/env bash
#
# site_refresh.sh - replace this host's site containers when Ubuntu ships a
# security fix for something in their image (specs/multi_tenant_host_hardening.md
# D9, B7), on a site container engine host and on a Docker host alike.
#
# Version: 1.12 - the image also carries the supervisor and root's copy of the converger; the unit asks before
#                 each run whether root may run the tree it points into
# Version: 1.11 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.10 - a package list the check container could not fetch fails the check, naming it
#                (APT::Update::Error-Mode=any: by itself apt-get update answers 0, and a base read
#                against its own old lists waits for nothing)
# Version: 1.9 - A hold names the start command and filter its replacement failed against, beside the base, and
#                a change in any of them lifts it: the release that fixes a start command reaches the site
#                the broken one held (reviewer2 B7 F1)
# Version: 1.8 - A site is due as well when its image was built with another start command than this tree's
#                (joinery.start, install.sh 3.66): the command is copied into the image, so a fix to
#                _site_start.sh reached no running site until its base changed (specs/no_plugin_root.md B7)
# Version: 1.7 - sites_behind: a running site on an older base that lacks a version of PHP, Apache,
#                OpenSSL or PostgreSQL the current base has (its own dpkg status, read through
#                /proc/PID/root), which the hourly check replaces at once: a site stopped through a
#                cycle and started later ran its old base until the night (B24)
# Version: 1.6 - the timer installs where the tree is its owner's alone, the owner the host converger trusts
#                (_tree_trust.sh, config/tree_owner), as security_check.sh 1.4 does
# Version: 1.5 - a base built from other package fixes ahead of Ubuntu than the host would build it with now
#                (its joinery.package_fixes label, against install.sh package_fixes_label) is due for a fix,
#                naming the sources that differ, so the host replaces its sites at once; only sources the
#                base installs count, so a Postfix fix never replaces a site
#                (specs/package_fixes_ahead_of_ubuntu.md WP4)
# Version: 1.4 - a site with a memory budget whose container lacks unbounded memory locking is due
#                (the run spec's --ulimit memlock=-1:-1, specs/unseal_daemon.md Q1)
# Version: 1.3 - Docker hosts too (fleet_security_patching.md WP4, B10): host housekeeping installs the
#                timer wherever Docker runs sites, and a site Docker made before run specs is counted
#                and replaced (recreate_site.sh 1.5 records its run spec first); a Docker host with no
#                site builds no base. start runs the nightly service now, for the host agent's
#                refresh_site_containers word (Refresh now on the host's node page). The check container's
#                three capabilities are three flags: Docker refuses a comma list, which Podman takes
#                (box proof: every Docker check failed, exit 125, so no fix was ever found there). A fresh
#                base is checked in turn, so the state names what the new base waits for, not the old.
# Version: 1.2 - A site is due as well when its container was made under another system call filter
#                than the host's (joinery.seccomp, _site_run_spec.sh 1.17); the log names why each is
#                replaced (multi_tenant_host_hardening WP3).
# Version: 1.1 - reviewer2's WP8 review: a hold is a site's own (held/SITE), and the run goes on
#                with the other sites; it stops only when a second site rolls back on the same base,
#                or one is left down, so one tenant's site cannot hold every other tenant's fix (G1,
#                owner 2026-10-17). Each site's replacement is bounded (G2). The check counts what a
#                full upgrade would install, by the -security pocket's own name, in a container with
#                only apt's three file capabilities (G9, G15); a failed check still replaces the sites due on the
#                current base. The base builds at the lowest best-effort I/O priority and under a
#                memory limit (G10). install checks the files the build and every site image take,
#                stops the timer when the tree is not root's alone, and loads nothing first (G12). The
#                holds are recreate_site.sh's to write; a hold on a site left down outlives a new base
#                (the site is still down, and a new base is no new try for it).
# Version: 1.0
#
# A site container's OS is its image's, and nothing inside it installs a fix:
# the official ubuntu image switches apt's daily run off. Everything a site
# keeps is on volumes, so it is patched by replacing its container on a freshly
# built image (recreate_site.sh). This decides when, nightly, from a systemd
# timer host housekeeping installs on every container host.
#
#   site_refresh.sh check          ask a throwaway container of the base what apt would install;
#                                  record it; change nothing else
#   site_refresh.sh run            check; on a security fix (or a base this tree would build
#                                  differently) build the base fresh; then replace every due
#                                  site, one at a time
#   site_refresh.sh start          start the nightly service now and return (Refresh now); its
#                                  outcome is in the state file, as a night's is
#   site_refresh.sh status         the last check and run (the state file), and the holds
#   site_refresh.sh clear [SITE]   lift the holds failed replacements placed, or one site's
#   site_refresh.sh install        write and enable the timer (root, this tree root's own)
#
# A fix is something apt-get -s full-upgrade would install from the release's
# -security pocket; -updates alone starts no cycle, and the fresh build installs
# those too. The base is also due when there is none at this tree's
# BASE_IMAGE_VERSION, or when this tree's server setup differs from the one the
# base was built with (its joinery.install_sh_hash label). A site is due when
# its image does not carry the current base's id (joinery.base_id), so a cycle
# stopped part way is finished on a later night, and when its container was
# made under another system call filter than the host's (joinery.seccomp): the
# engine reads the filter only when it makes a container, so a release that
# changes it reaches every site the night after. It is due as well when its
# image was built with another start command than this tree's _site_start.sh
# (joinery.start): the image's command is its own copy.
#
# A replacement that is rolled back (recreate_site.sh 3) holds that site
# (held/SITE, naming the base) and the run goes on with the others: one site
# failing says "that site". A second site rolled back on the same base, or a
# site left down (4), says "the base" (or the host), and the run stops; while
# that stands a run only checks. A site's hold is lifted by a new base, by its
# own replacement succeeding, or by clear; a site left down stays held across a
# new base, until it is replaced or cleared. recreate_site.sh writes the holds.
#
# State: /var/lib/joinery/site-refresh: state (key=value, read by
# host_report.sh), held/, and logs. A test, never root, runs it under
# JOINERY_SITE_STATE_ROOT, which stands in for / in every path it keeps.

set -uo pipefail

CMD="${1:-}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TROOT=""
if [ "$(id -u)" -ne 0 ] && [ -n "${JOINERY_SITE_STATE_ROOT:-}" ]; then
    TROOT="${JOINERY_SITE_STATE_ROOT%/}"
fi
STATE_DIR="${TROOT}/var/lib/joinery/site-refresh"
STATE="${STATE_DIR}/state"
HELD_DIR="${STATE_DIR}/held"
RECREATE="${HERE}/../sysadmin_tools/recreate_site.sh"
UNIT_DIR="${TROOT}/etc/systemd/system"
ETC="${TROOT}/etc"
MIN_FREE_BYTES="${SITE_REFRESH_MIN_FREE_BYTES:-3221225472}"   # 3 GiB for a fresh base
CHECK_TIMEOUT="${SITE_REFRESH_CHECK_TIMEOUT:-600}"
SITE_TIMEOUT="${SITE_REFRESH_SITE_TIMEOUT:-2700}"           # one site's replacement, past its own bounds
BUILD_MEMORY="${SITE_REFRESH_BUILD_MEMORY:-2g}"             # the base build's steps
PROC="${SITE_REFRESH_PROC:-/proc}"                          # tests only: another folder
# What a site faces the internet with, as security_check.sh names it critical.
CRITICAL_RE='^(php[0-9]|libapache2-mod-php|apache2|libssl|openssl|postgresql|libpq)'

say()  { echo "site_refresh: $*"; }
die()  { echo "site_refresh: $*" >&2; exit 1; }
now()  { date -u +%Y-%m-%dT%H:%M:%SZ; }
# Text a state line can hold: one line, the characters a reason is made of.
clean() { printf '%s' "$1" | tr '\n\t' '  ' | tr -cd "A-Za-z0-9 ,.:;/()_'=+@-" | cut -c1-300; }

case "$CMD" in check|run|start|status|clear|install) ;; *)
    echo "usage: site_refresh.sh check|run|start|status|clear [SITE]|install" >&2; exit 2 ;;
esac
[ "$(id -u)" -eq 0 ] || [ -n "$TROOT" ] || die "run as root on the container host"

if [ "$CMD" = status ]; then
    [ -f "$STATE" ] && cat "$STATE" || echo "no check has run on this host"
    for f in "${HELD_DIR}"/*; do
        [ -f "$f" ] || continue
        echo "--- held: $(basename "$f")"; cat "$f"
    done
    exit 0
fi
# --- start: the nightly run, now ---------------------------------------------
# The service the timer starts, so the run keeps its own bounds, lock and log,
# and the caller (the host agent) does not wait for it. Only where the timer is
# on: install turns it off for a tree that is not root's alone.
if [ "$CMD" = start ]; then
    # D-Bus restarts for a few seconds when an update replaces it (the hourly
    # check's at-once install can), and a systemctl call in that window fails:
    # each is tried three times, two seconds apart (reviewer2).
    sctl() { local i; for i in 1 2 3; do systemctl "$@" && return 0; [ "$i" -lt 3 ] && sleep "${SITE_REFRESH_SYSTEMCTL_PAUSE:-2}"; done; return 1; }
    [ -f "${UNIT_DIR}/joinery-site-refresh.service" ] \
        || die "the nightly replacement is not installed on this host; host housekeeping installs it on a container host"
    sctl is-enabled --quiet joinery-site-refresh.timer 2> /dev/null \
        || die "the nightly replacement's timer is off on this host (site_refresh.sh install says why), or systemd did not answer in three tries; nothing was started"
    if [ "$(sctl show -p ActiveState --value joinery-site-refresh.service 2> /dev/null)" = activating ]; then
        say "a run is already under way"; exit 0
    fi
    sctl start --no-block joinery-site-refresh.service || die "the run could not be started: systemd refused it three times"
    say "a run has started; the host report shows what it did when it ends"
    exit 0
fi
if [ "$CMD" = clear ]; then
    one="${2:-}"
    if [ -n "$one" ]; then
        [[ "$one" =~ ^[a-z0-9][a-z0-9_-]{0,49}$ ]] || die "'${one:0:60}' is not a site name"
        if [ -f "${HELD_DIR}/${one}" ]; then rm -f "${HELD_DIR}/${one}" && say "${one}'s hold is lifted; the next run replaces it"; else say "${one} is not held"; fi
    else
        n=0; for f in "${HELD_DIR}"/*; do [ -f "$f" ] && rm -f "$f" && n=$((n + 1)); done
        say "${n} hold(s) lifted; the next run replaces the due sites"
    fi
    exit 0
fi
# --- install: the timer -------------------------------------------------------
if [ "$CMD" = install ]; then
    # A root timer runs this tree as root, so the tree must be root's alone:
    # a tree another account can write would make the timer a way to run
    # anything as root.
    # Its owner is the one the host converger trusts (_tree_trust.sh: the
    # site's config/tree_owner record, root where there is none).
    tree="$(cd "${HERE}/../.." && pwd)"
    want_owner=0
    owner_name=root
    if [ -n "$TROOT" ]; then
        want_owner="$(id -u)"; owner_name="$(id -un)"   # a test's tree is its own
    elif [ -f "${HERE}/_tree_trust.sh" ]; then
        # shellcheck source=_tree_trust.sh
        . "${HERE}/_tree_trust.sh"
        owner_name="$(joinery_tree_owner_record "$tree" 2> /dev/null)" || owner_name=root
        want_owner="$(id -u "$owner_name" 2> /dev/null)" || { want_owner=0; owner_name=root; }
    fi
    # Each run asks again first, where the tree is a site's.
    CONDITION=""
    if [ -f "${HERE}/_tree_trust.sh" ]; then
        CONDITION="$(. "${HERE}/_tree_trust.sh"; joinery_tree_condition "$tree")"
        [ -z "$CONDITION" ] || CONDITION="${CONDITION}
"
    fi
    # A tree that is not (any more) root's alone stops a timer already on:
    # housekeeping runs install every minute, so it comes back once it is.
    refuse_tree() {
        if systemctl is-enabled --quiet joinery-site-refresh.timer 2> /dev/null; then
            systemctl disable --now joinery-site-refresh.timer > /dev/null 2>&1 && say "the timer is stopped until the tree is its owner's alone again"
        fi
        die "$1"
    }
    # Every file the run executes, copies into the base build (run there as
    # root) or into every site's image.
    for p in "$tree" "$tree/maintenance_scripts" "$HERE" "${HERE}/../sysadmin_tools" \
             "${HERE}/site_refresh.sh" "${HERE}/install.sh" "${HERE}/_site_run_spec.sh" "${HERE}/_site_engine.sh" \
             "${HERE}/_host_files.sh" "${HERE}/Dockerfile.base" "${HERE}/Dockerfile.template" \
             "${HERE}/_site_start.sh" "${HERE}/_site_supervisor.sh" "${HERE}/_plugin_installers_start.sh" \
             "${HERE}/default_virtualhost.conf" "$RECREATE"; do
        [ -e "$p" ] || refuse_tree "${p} is missing; the timer was not installed"
        read -r owner mode < <(stat -L -c '%u %a' "$p")
        [ "$owner" = "$want_owner" ] && [ $(( 8#$mode & 8#022 )) -eq 0 ] \
            || refuse_tree "${p} is not ${owner_name}'s alone (owner ${owner}, mode ${mode}); a root timer will not run from this tree"
    done
    svc="$(cat <<EOF
# Written by site_refresh.sh install (specs/multi_tenant_host_hardening.md D9).
[Unit]
Description=Joinery: replace site containers when Ubuntu ships a fix
After=network-online.target podman-restart.service
Wants=network-online.target

[Service]
Type=oneshot
${CONDITION}ExecStart=/bin/bash ${HERE}/site_refresh.sh run
TimeoutStartSec=6h
EOF
)"
    tmr="$(cat <<'EOF'
# Written by site_refresh.sh install: nightly, ending before the fleet's backup
# window (03:00 UTC) and the update run (05:30 UTC); a missed night is not
# run at the next boot.
[Unit]
Description=Joinery: nightly check for fixes to the site containers' OS

[Timer]
OnCalendar=*-*-* 01:30 UTC
RandomizedDelaySec=30m
Persistent=false

[Install]
WantedBy=timers.target
EOF
)"
    changed=0
    mkdir -p "$UNIT_DIR" || die "${UNIT_DIR} could not be made"
    write_unit() {  # FILE TEXT
        if [ ! -f "$1" ] || [ "$(cat "$1")" != "$2" ]; then
            printf '%s\n' "$2" > "${1}.new" && chmod 644 "${1}.new" && mv -f "${1}.new" "$1" || die "${1} could not be written"
            changed=1
        fi
    }
    write_unit "${UNIT_DIR}/joinery-site-refresh.service" "$svc"
    write_unit "${UNIT_DIR}/joinery-site-refresh.timer" "$tmr"
    if [ "$changed" -eq 1 ]; then
        systemctl daemon-reload || die "systemd did not reload"
    fi
    if ! systemctl is-enabled --quiet joinery-site-refresh.timer 2> /dev/null || ! systemctl is-active --quiet joinery-site-refresh.timer 2> /dev/null; then
        systemctl enable --now joinery-site-refresh.timer > /dev/null 2>&1 || die "the timer could not be enabled"
        changed=1
    fi
    # The first state says when the timer began, so a timer that never runs
    # is seen (the plane warns when no check has passed for two days).
    if [ ! -f "$STATE" ]; then
        mkdir -p "$STATE_DIR" && chmod 755 "$STATE_DIR" && printf 'installed_at=%s\n' "$(now)" > "$STATE" && chmod 644 "$STATE"
    elif ! grep -q '^installed_at=..*' "$STATE"; then
        { grep -v '^installed_at=' "$STATE"; printf 'installed_at=%s\n' "$(now)"; } > "${STATE}.new" && chmod 644 "${STATE}.new" && mv -f "${STATE}.new" "$STATE"
    fi
    [ "$changed" -eq 1 ] && say "the nightly replacement timer is installed" || say "the nightly replacement timer is current"
    exit 0
fi

# install.sh, for its functions and BASE_IMAGE_VERSION (sourced, it returns
# before its dispatcher; it turns errexit on, which this script does not use).
[ -f "${HERE}/install.sh" ] || die "there is no install.sh beside this script"
# shellcheck source=install.sh
. "${HERE}/install.sh" || die "install.sh could not be loaded"
set +e
# shellcheck source=_site_run_spec.sh
. "${HERE}/_site_run_spec.sh" || die "_site_run_spec.sh could not be loaded"
QUIET_MODE=1

# --- check --------------------------------------------------------------------
declare -A S=()
state_load() { local k v; [ -f "$STATE" ] || return 0; while IFS='=' read -r k v; do [ -n "$k" ] && S[$k]="$v"; done < "$STATE"; }
state_save() {
    local tmp k
    mkdir -p "$STATE_DIR" && chmod 755 "$STATE_DIR"
    tmp="$(mktemp "${STATE_DIR}/.state.XXXXXX")" || return 1
    for k in installed_at checked_at checked_ok_at check check_error pending pending_security security_packages package_fixes base_version base_id base_built_at base_due \
             ran_at run run_error replaced passed_over sites sites_due sites_behind; do
        printf '%s=%s\n' "$k" "$(clean "${S[$k]:-}")" >> "$tmp"
    done
    chmod 644 "$tmp" && mv -f "$tmp" "$STATE"
}
held_get() { sed -n "s/^$2=//p" "${HELD_DIR}/$1" 2>/dev/null | head -1; }   # SITE KEY
# A site held on what its replacement failed against: the current base, and,
# where its hold names them (recreate_site.sh 1.7), this tree's start command
# and the host's system call filter. A change in any of them is a new try.
held_now() {
    local f="${HELD_DIR}/$1"
    [ -f "$f" ] && [ "$(held_get "$1" base)" = "${BASE_ID_FULL:0:12}" ] || return 1
    if grep -q '^start=' "$f" 2>/dev/null && [ -n "${START_ID:-}" ]; then
        [ "$(held_get "$1" start)" = "$START_ID" ] || return 1
    fi
    if grep -q '^filter=' "$f" 2>/dev/null; then
        [ "$(held_get "$1" filter)" = "$(run_spec_seccomp_hash 2>/dev/null)" ] || return 1
    fi
    return 0
}
# The run stops: a site left down on this base, or two rolled back on it.
stopped_reason() {
    local f site n=0 down=""
    for f in "${HELD_DIR}"/*; do
        [ -f "$f" ] || continue
        site="$(basename "$f")"
        held_now "$site" || continue
        n=$((n + 1))
        [ "$(held_get "$site" outcome)" = down ] && down="$site"
    done
    if [ -n "$down" ]; then echo "${down} was left down"; return 0; fi
    if [ "$n" -ge 2 ]; then echo "${n} sites' replacements rolled back on this base"; return 0; fi
    return 1
}

BASE_REF="joinery-base:${BASE_IMAGE_VERSION}"
# The start command a replacement would build in (recreate_site.sh copies this
# tree's); empty, and so no reason to replace, when it cannot be read.
START_ID="$(site_start_hash "$HERE")" || START_ID=""
ENGINE="$(site_engine_bin)" || die "this machine's container engine could not be named"
command -v "$ENGINE" > /dev/null 2>&1 || die "${ENGINE} is not installed here"

# Sets S[base_*] for the current base image.
read_base() {
    local id created
    id="$(base_image_id)" || id=""
    S[base_version]="$BASE_IMAGE_VERSION"
    S[base_id]="${id:0:12}"
    BASE_ID_FULL="$id"
    created="$(site_engine image inspect -f '{{.Created}}' "$BASE_REF" 2>/dev/null | head -1)"
    S[base_built_at]="$(date -u -d "${created% UTC}" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || true)"
}

# The check: what a full upgrade would install in a throwaway container of the
# base, which holds only the three file capabilities apt's lists need (with
# none, every index fetch fails on se1), and runs apt as root without dropping
# to _apt.
# A full upgrade counts a fix that needs a new package too; a fresh build
# installs it. The container also names the base's installed packages (VER
# lines), from which BASE_CRITICAL keeps the critical ones, for sites_behind.
do_check() {
    local out rc lines sec
    S[checked_at]="$(now)"; S[check_error]=""; BASE_CRITICAL=""
    read_base
    if [ -z "$BASE_ID_FULL" ]; then
        S[check]="ok"; S[base_due]="missing"; S[pending]=""; S[pending_security]=""; S[security_packages]=""
        return 0
    fi
    out="$(exec 7>&-; timeout --kill-after=10 "$CHECK_TIMEOUT" "$ENGINE" run --rm --memory 512m --pids-limit 512 \
        --cap-drop=ALL --cap-add=CHOWN --cap-add=DAC_OVERRIDE --cap-add=FOWNER --security-opt=no-new-privileges --entrypoint bash "$BASE_REF" -c \
        'dpkg-query -W -f "\${db:Status-Status} \${Package}=\${Version}\n" 2> /dev/null | sed -n "s/^installed /VER /p"; A="-o APT::Sandbox::User=root"; U="$(apt-get $A -o APT::Update::Error-Mode=any update -qq 2>&1)" || { echo "UPDATE_FAILED $(echo "$U" | sed -n "s/^[EW]: //p" | head -1)"; exit 0; }; apt-get $A -s -q full-upgrade 2> /dev/null | grep "^Inst " || true' 2>&1 < /dev/null)"
    rc=$?
    BASE_CRITICAL="$(sed -n 's/^VER //p' <<< "$out" | grep -E "${CRITICAL_RE}" | sort -u)"
    if [ "$rc" -ne 0 ] || grep -q '^UPDATE_FAILED' <<< "$out"; then
        S[check]="failed"
        S[check_error]="$( [ "$rc" -ne 0 ] && echo "the check container exited ${rc}: $(tail -1 <<< "$out")" || echo "not every package list could be fetched in the check container: $(sed -n 's/^UPDATE_FAILED *//p' <<< "$out" | head -1)")"
        return 1
    fi
    lines="$(grep '^Inst ' <<< "$out")"
    S[check]="ok"; S[checked_ok_at]="${S[checked_at]}"
    S[pending]="$(grep -c '^Inst ' <<< "$lines")"
    # The pocket by its own name (".../resolute-security [amd64]"), never a
    # package whose name holds the word.
    sec="$(grep -E '/[a-z0-9]+-security([], ]|$)' <<< "$lines")"
    S[pending_security]="$(grep -c '^Inst ' <<< "$sec")"
    S[security_packages]="$(awk '{print $2}' <<< "$sec" | head -20 | paste -sd ' ')"
    local label want fixes_have fixes_want fixes_differ
    label="$(site_engine image inspect -f '{{index .Config.Labels "joinery.install_sh_hash"}}' "$BASE_REF" 2>/dev/null)"
    want="$(compute_install_sh_hash)"
    # Package fixes ahead of Ubuntu: a base built from other fixes than the
    # host would build it with now (a new fix, one handed back to Ubuntu, one
    # retired) is due for a fix, and names the sources that differ, which the
    # hourly check reads as critical. A base from before the label had none.
    fixes_have="$(site_engine image inspect -f '{{index .Config.Labels "joinery.package_fixes"}}' "$BASE_REF" 2>/dev/null)"
    [[ "$fixes_have" =~ ^(none|[a-z0-9][a-z0-9.+-]*=[A-Za-z0-9.+:~-]+(,[a-z0-9][a-z0-9.+-]*=[A-Za-z0-9.+:~-]+)*)$ ]] || fixes_have="none"
    fixes_want="$(package_fixes_label)"
    fixes_differ=""
    if [ "$fixes_have" != "$fixes_want" ]; then
        fixes_differ="$(comm -3 <(tr ',' '\n' <<< "$fixes_have" | grep -v '^none$' | sort) <(tr ',' '\n' <<< "$fixes_want" | grep -v '^none$' | sort) \
            | tr -d '\t' | cut -d= -f1 | sort -u | paste -sd ' ')"
    fi
    S[package_fixes]="$fixes_want"
    if [ -n "$fixes_differ" ]; then
        S[base_due]="fix"
        S[security_packages]="$(printf '%s %s' "$fixes_differ" "${S[security_packages]}" | tr ' ' '\n' | sed '/^$/d' | awk '!seen[$0]++' | head -20 | paste -sd ' ')"
    elif [ "${S[pending_security]}" -gt 0 ]; then
        S[base_due]="fix"
    elif [ -n "$label" ] && [ "$label" != "unknown" ] && [ "$label" != "$want" ]; then
        S[base_due]="setup_changed"
    else
        S[base_due]="no"
    fi
    return 0
}

# The sites on this host: running containers with a run spec, and on Docker a
# site made before run specs (its SITENAME is its name), whose replacement
# records one. Prints one name a line.
host_sites() {
    local c
    while IFS= read -r c; do
        [[ "$c" =~ ^[a-z0-9][a-z0-9_-]{0,49}$ ]] || continue
        if ! run_spec_exists "$c"; then
            site_engine_is_podman && continue
            # Stdin is /dev/null: it is this loop's list of containers.
            grep -qx "SITENAME=${c}" \
                < <(site_engine inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$c" 2> /dev/null < /dev/null) || continue
        fi
        printf '%s\n' "$c"
    done < <(site_engine ps --format '{{.Names}}' 2>/dev/null | sort)
}
# Due: on an image that does not carry the current base's id, or built with
# another start command than this tree's (its joinery.start label, START_ID;
# none on an image built before the label), or, on the site
# engine, made under another system call filter than the host's (its
# joinery.seccomp label, run_spec_seccomp_hash; none on a container made before
# the label), or with a memory budget and no unbounded memory locking (a
# container made before run_spec_args gave it, or given its budget live).
# Quiet, held stopped and held sites are never due. DUE_WHY says which.
site_due() {
    local site="$1" img label want
    DUE_WHY=""
    [ -e "${ETC}/joinery/sites/${site}/quiet" ] && return 1
    [ -e "${ETC}/joinery/sites/${site}/held" ] && return 1
    held_now "$site" && return 1
    img="$(site_engine inspect -f '{{.Image}}' "$site" 2>/dev/null)" || return 1
    label="$(site_engine image inspect -f '{{index .Config.Labels "joinery.base_id"}}' "$img" 2>/dev/null)"
    if [ "$label" != "$BASE_ID_FULL" ]; then DUE_WHY="an older base"; return 0; fi
    if [ -n "$START_ID" ]; then
        label="$(site_engine image inspect -f '{{index .Config.Labels "joinery.start"}}' "$img" 2>/dev/null)"
        if [ "$label" != "$START_ID" ]; then DUE_WHY="an older start command"; return 0; fi
    fi
    # Docker names it memlock with -1; Podman RLIMIT_MEMLOCK with the largest
    # unsigned value.
    if [ -n "$(run_spec_get "$site" memory 2>/dev/null)" ]; then
        label="$(site_engine inspect -f '{{range .HostConfig.Ulimits}}{{.Name}}={{.Hard}} {{end}}' "$site" 2>/dev/null)" || return 1
        if ! grep -qxE '(rlimit_)?memlock=(-1|18446744073709551615)' < <(printf '%s\n' $label | tr 'A-Z' 'a-z'); then
            DUE_WHY="no unbounded memory locking"; return 0
        fi
    fi
    site_engine_is_podman || return 1
    want="$(run_spec_seccomp_hash)" || return 1
    label="$(site_engine inspect -f '{{index .Config.Labels "joinery.seccomp"}}' "$site" 2>/dev/null)"
    if [ "$label" != "$want" ]; then DUE_WHY="an older system call filter"; return 0; fi
    return 1
}
# Behind: a due site on an older base, missing one of the current base's
# critical package versions (BASE_CRITICAL) from its own dpkg status. Prints
# the packages it lacks, comma separated; nothing when it lacks none, or its
# status cannot be read. A site is a base and more, so every base package is
# in it.
site_behind() {
    local pid status
    [ -n "${BASE_CRITICAL:-}" ] || return 0
    pid="$(site_engine inspect -f '{{.State.Pid}}' "$1" 2> /dev/null < /dev/null)"
    [[ "$pid" =~ ^[1-9][0-9]*$ ]] || return 0
    status="${PROC}/${pid}/root/var/lib/dpkg/status"
    [ -r "$status" ] || return 0
    grep -vxFf <(awk '/^Package: /{p=$2} /^Status: /{i=($4=="installed")} /^Version: /{v=$2}
        /^$/{if(i&&p!="")print p"="v; p=""; i=0; v=""} END{if(i&&p!="")print p"="v}' "$status") <<< "$BASE_CRITICAL" \
        | cut -d= -f1 | head -6 | paste -sd ','
}
count_due() {
    local s n=0 d=0 lacks behind=()
    while IFS= read -r s; do
        n=$((n + 1))
        site_due "$s" || continue
        d=$((d + 1))
        [ "$DUE_WHY" = "an older base" ] || continue
        lacks="$(site_behind "$s")"
        [ -n "$lacks" ] && behind+=("${s}:${lacks}")
    done < <(host_sites)
    S[sites]="$n"; S[sites_due]="$d"; S[sites_behind]="${behind[*]}"
}

mkdir -p "${TROOT}/run/joinery" && chmod 755 "${TROOT}/run/joinery"
exec 7>>"${TROOT}/run/joinery/site-refresh.lock" || die "the lock ${TROOT}/run/joinery/site-refresh.lock could not be opened"
flock -n 7 || { say "another run is under way"; exit 0; }

state_load
if [ "$CMD" = check ]; then
    do_check; rc=$?
    count_due; state_save
    say "check: ${S[check]}${S[check_error]:+ (${S[check_error]})}; ${S[pending_security]:-?} security fixes of ${S[pending]:-?} updates pending; base due: ${S[base_due]:-?}; ${S[sites_due]} of ${S[sites]} sites due"
    exit "$rc"
fi

# --- run ----------------------------------------------------------------------
S[ran_at]="$(now)"; S[run_error]=""; S[replaced]=""; S[passed_over]=""
mkdir -p "${STATE_DIR}/logs" && chmod 700 "${STATE_DIR}/logs" || die "${STATE_DIR}/logs could not be made"
# A failed check (a mirror down) builds nothing; the sites already due on the
# current base need no check, and are replaced.
if ! do_check; then
    say "the check failed: ${S[check_error]}; replacing only the sites due on the current base"
elif [ "${S[base_due]}" != "no" ] && ! site_engine_is_podman && [ -z "$(host_sites)" ]; then
    # A Docker host with no site: nothing would run on a new base, and the
    # next site installed builds what it needs.
    say "no site container runs on this host; the base is not built (${S[base_due]})"
elif [ "${S[base_due]}" != "no" ]; then
    graph="$(if site_engine_is_podman; then site_engine info --format '{{.Store.GraphRoot}}'; else site_engine info -f '{{.DockerRootDir}}'; fi 2>/dev/null)"
    free="$(df -B1 --output=avail "${graph:-/}" 2>/dev/null | tail -1 | tr -d ' ')"
    if ! [[ "$free" =~ ^[0-9]+$ ]] || [ "$free" -lt "$MIN_FREE_BYTES" ]; then
        S[run]="base_failed"; S[run_error]="only ${free:-an unknown number of} bytes free where the engine keeps images (${graph:-?}); a fresh base needs ${MIN_FREE_BYTES}"
        count_due; state_save
        say "${S[run_error]}"; exit 0
    fi
    say "building the base fresh (${S[base_due]}: ${S[pending_security]:-0} security fixes)"
    # Best-effort at its lowest, not idle: idle I/O can starve behind a host's
    # databases, and is ignored by the multi-queue schedulers anyway.
    # Bounded (an hour; it is about three minutes), and a build that fails
    # leaves no working container of its own behind (no prune takes those).
    wc_now() { site_engine_is_podman && "$ENGINE" ps -a --external --format '{{.ID}} {{.Names}}' 2> /dev/null 7>&- | awk '$2 ~ /-working-container(-[0-9a-z]+)?$/ { print $1 }' | sort; }
    WC_BEFORE="$(wc_now)"
    if ! timeout --kill-after=60 "${SITE_REFRESH_BASE_SECONDS:-3600}" nice -n 10 ionice -c 2 -n 7 bash "${HERE}/install.sh" -q build-base --fresh --memory="$BUILD_MEMORY" \
            > "${STATE_DIR}/logs/base.build.log" 2>&1 7>&- < /dev/null; then
        for id in $(comm -13 <(printf '%s\n' "$WC_BEFORE") <(wc_now)); do
            timeout 60 "$ENGINE" rm -f --storage "$id" > /dev/null 2>&1 7>&-
        done
        S[run]="base_failed"; S[run_error]="the base did not build: $(tail -1 "${STATE_DIR}/logs/base.build.log")"
        count_due; state_save
        say "${S[run_error]} (log: ${STATE_DIR}/logs/base.build.log)"; exit 0
    fi
    read_base
    say "built ${BASE_REF} (${S[base_id]})"
    # The new base is checked in turn, so the state says what it waits for,
    # not what the old one did: a fixed fleet read as still waiting
    # (se1, 2026-10-22: 15 PHP fixes shown after they were built in).
    do_check || say "the new base could not be checked: ${S[check_error]}"
fi
[ -n "${BASE_ID_FULL:-}" ] || read_base

# A hold on a base, start command or filter that is no longer current is
# lifted: each is a new try. Not a site left down: it is still down, and needs a replacement or clear.
for f in "${HELD_DIR}"/*; do
    [ -f "$f" ] || continue
    site="$(basename "$f")"
    held_now "$site" && continue
    [ "$(held_get "$site" outcome)" = down ] && continue
    rm -f "$f" && say "a new base, start command or filter lifts ${site}'s hold"
done
if why="$(stopped_reason)"; then
    S[run]="held"; count_due; state_save
    say "held: ${why}; clear the holds, or replace the sites with recreate_site.sh, once that is put right"
    exit 0
fi

replaced=() passed=()
outcome="nothing_due"
while IFS= read -r site; do
    site_due "$site" || continue
    say "replacing ${site} (${DUE_WHY})"
    # Without this run's lock (descriptor 7): the containers it starts would
    # inherit it, and their monitors would hold it for good. Stdin is
    # /dev/null: it is this loop's list of sites, and an engine call that
    # reads stdin took the rest of the list (se1: one site of three replaced).
    # Bounded: past its own bounds, one site costs only its own slot.
    out="$(RECREATE_BUILD_LOG="${STATE_DIR}/logs/${site}.build.log" timeout --kill-after=60 "$SITE_TIMEOUT" \
        bash "$RECREATE" "$site" 2>&1 7>&- < /dev/null)"; rc=$?
    printf '%s\n' "$out" | sed "s/^/  ${site}: /"
    last="$(tail -1 <<< "$out")"
    down="$(sed -n 's/.*"down_seconds":\([0-9.]*\).*/\1/p' <<< "$last")"
    reason="$(sed -n 's/.*"reason":"\(.*\)"}$/\1/p' <<< "$last")"
    case "$rc" in
        0) replaced+=("${site}:${down:-?}"); outcome="replaced" ;;
        2) passed+=("${site}:busy") ;;
        3) say "${site} is held: rolled back (${reason})" ;;
        4) say "${site} is held: left down (${reason})" ;;
        124|137) passed+=("${site}:timed_out"); S[run_error]="${site}: its replacement passed ${SITE_TIMEOUT} s and was stopped" ;;
        *) passed+=("${site}:refused") ; S[run_error]="${site}: $(clean "$reason")" ;;
    esac
    if why="$(stopped_reason)"; then
        outcome="held"
        say "the run stops: ${why}"
        break
    fi
done < <(host_sites)
if [ "$outcome" != held ]; then
    held_any=0; for f in "${HELD_DIR}"/*; do [ -f "$f" ] && held_any=1; done
    if [ "${#passed[@]}" -gt 0 ] || [ "$held_any" -eq 1 ]; then outcome="incomplete"; fi
fi

site_engine image prune -f --filter until=10m > /dev/null 2>&1
S[run]="$outcome"
S[replaced]="${replaced[*]}"
S[passed_over]="${passed[*]}"
count_due; state_save
say "run: ${outcome}; replaced: ${S[replaced]:-none}; passed over: ${S[passed_over]:-none}; ${S[sites_due]} of ${S[sites]} sites still due"
exit 0
