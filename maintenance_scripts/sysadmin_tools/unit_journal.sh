#!/usr/bin/env bash
#
# unit_journal.sh - why one systemd unit is in the state it is in, as ONE JSON
# object on stdout: the unit's state, the result systemd recorded, its exit
# status, when it last ran, and the last N lines of its journal.
#
# Version: 1.5 - the platform's own timed services: joinery-security-check, joinery-package-fix-auto,
#                joinery-site-refresh, joinery-limits (agent 1.156.4)
# Version: 1.4 - a window anywhere in the last week (two integers, minutes back from now) and a count of
#                one compiled marker over a window (agent 1.149.4). The answer gains window and count,
#                null when not asked for.
# Version: 1.3 - joinery-host-converger: on a host with a data root its journal is the only record
#                of which installer failed a run (agent 1.97.0)
# Version: 1.2 - joinery-mail-gateway, the mail apps gateway
# Version: 1.1 - postgresql reads the cluster unit (postgresql@16-main): the umbrella
#                postgresql.service is a /bin/true oneshot with no journal, so the word
#                answered -- No entries -- for the database on every node
# Version: 1.0 - the unit_journal observe word of
#                specs/disk_headroom_and_unit_diagnosis.md § 8. The agent runs
#                this file, verified against the release manifest, with two
#                argv elements it has already validated.
#
# THE CONTRACT, which tests/integration/unit_journal_gate.sh pins:
#
#   - FIVE arguments, all closed; the last three may be absent or "-" (an
#     older agent sends two). After the unit and the line count: how many
#     minutes back from now the window ENDS (0..10080), how many minutes long
#     it is (1..60, or 1..10080 with a marker), and a marker from the compiled
#     list below. The two ends of the window are computed HERE, in seconds,
#     and given to journalctl as @SECONDS: no text of the caller's reaches a
#     command line, and there is no since, until, pattern or format to pass.
#     With a window the answer is the FIRST lines of it, with how many lines
#     the whole window holds. With a marker the answer is one number and no
#     line.
#   - The first TWO, both closed. The unit must be a member of the compiled
#     list below — the list is a MIRROR of the enum in the agent's
#     observe_unit_journal.go, and either alone refuses. There is no path, no
#     pattern, no "all units", and no way to name a unit that is not here.
#   - The line count is 1..200 and is clamped here, not trusted.
#   - Every key is ALWAYS present. A fact this run cannot read is the string
#     unknown for that key and never an error for the whole object; the exit
#     code is 0 whenever the object was printed.
#   - The journal text is the one thing here that is not a compiled fact, and
#     it is handled as hostile: control characters are dropped, invalid UTF-8
#     is dropped, quotes and backslashes are escaped, each line is capped, and
#     the number of lines is capped. The AGENT redacts what this prints before
#     it leaves the machine (ScriptSpec.Redact) — the node is the last place
#     that sees a credential, an address or a mail recipient in a log line.
#     A tab becomes a space and every other control character is dropped: an
#     unescaped control character inside a JSON string is what makes an object
#     unparseable at the other end.
#   - READ ONLY: systemctl show and list-units, journalctl. Nothing here starts, stops or
#     resets anything.
#
# Runs on: any systemd host. A machine without systemd prints the object with
# unknowns and an empty line list.

set -u
export LC_ALL=C

CMD_TIMEOUT=20          # seconds per external command
MAX_LINES=200           # the agent's cap, mirrored
MAX_LINE_CHARS=2000     # one journal line, capped

# THE CLOSED LIST. A mirror of unitJournalUnits in the agent's
# observe_unit_journal.go and of UNIT_JOURNAL_UNITS in the plane's
# JobCommandBuilder. Three copies on purpose: the plane offers the list, the
# agent validates against it, and the node refuses anything outside it whatever
# the other two say.
#
# The five the Host card already names, the agent itself, and the housekeeping
# units that turn up failed on an ordinary Debian box — which is the whole
# reason this word exists: man-db.service failed on a node and the plane could
# name it and not ask why.
UNITS=(
    fail2ban apache2 cron postgresql
    joinery-agent
    man-db unattended-upgrades logrotate
    apt-daily apt-daily-upgrade
    fstrim e2scrub_all
    joinery-mail-gateway
    joinery-host-converger
    joinery-security-check joinery-package-fix-auto joinery-site-refresh joinery-limits
)

MAX_AGO_MINUTES=10080   # a week: how far back a window may end, and how long a counted one may be
MAX_WINDOW_MINUTES=60   # the longest window lines are read from

# THE MARKERS a count may name. A mirror of unitJournalCountMarkers in the
# agent's observe_unit_journal.go and of UNIT_JOURNAL_COUNT_MARKERS in the
# plane's JobCommandBuilder. Each is a pattern compiled here, matched against
# the message alone (journalctl -o cat), and what comes back is how many lines
# matched: never a line.
#
#   not_run           a root script the platform refused to run as root
#                     (RootEntry: "Not run: ... was started as root ...")
#   installer_failed  an installer the runner reported as failed
#                     ("core installers: WARNING - x failed")
#   exit_70           a process that ended with exit status 70, as systemd or
#                     a runner words it
marker_pattern() {
    case "$1" in
        not_run)          printf '%s' '^Not run: ' ;;
        installer_failed) printf '%s' 'installers?: WARNING - .* failed' ;;
        exit_70)          printf '%s' '(status=70(/|[^0-9]|$)|exit (status|code) 70([^0-9]|$)|exited 70([^0-9]|$))' ;;
        *)                return 1 ;;
    esac
}

run() { timeout "$CMD_TIMEOUT" "$@" 2>/dev/null; }
json_num_or_unknown() {
    if [[ "${1:-}" =~ ^[0-9]+$ ]]; then printf '%s' "$1"; else printf '"unknown"'; fi
}
# A compiled fact (a state, a result): reduced to a safe character set, so
# there is never anything to escape.
json_safe() {
    local s="${1//[^A-Za-z0-9._@:-]/}"
    printf '"%s"' "${s:0:64}"
}

# ---------------------------------------------------------------------------
# Arguments. Refusing here is the point of the word: an argument outside the
# list leaves with a reason on stderr and nothing read.
# ---------------------------------------------------------------------------
UNIT="${1:-}"
LINES="${2:-100}"

ok=0
for u in "${UNITS[@]}"; do [[ "$UNIT" == "$u" ]] && { ok=1; break; }; done
if (( ! ok )); then
    printf 'unit_journal: %s is not a unit this node will read\n' "${UNIT:0:64}" >&2
    exit 2
fi
[[ "$LINES" =~ ^[0-9]+$ ]] || LINES=100
(( LINES >= 1 )) || LINES=1
(( LINES <= MAX_LINES )) || LINES=$MAX_LINES

# The window and the marker. "-" or nothing is "not asked". Anything else that
# is not an integer in its range, or a marker on the list, refuses: a window
# that was asked for and silently not applied would answer a different
# question.
AGO="${3:--}"
WINDOW="${4:--}"
COUNT="${5:--}"
refuse() { printf 'unit_journal: %s\n' "$1" >&2; exit 2; }
COUNT_PATTERN=""
if [[ "$COUNT" != "-" ]]; then
    COUNT_PATTERN="$(marker_pattern "$COUNT")" || refuse "that is not a marker this node will count"
fi
if [[ "$AGO" != "-" ]]; then
    [[ "$AGO" =~ ^[0-9]{1,5}$ ]] && (( 10#$AGO <= MAX_AGO_MINUTES )) || refuse "ago_minutes is 0 to ${MAX_AGO_MINUTES}"
    AGO=$((10#$AGO))
fi
if [[ "$WINDOW" != "-" ]]; then
    window_max=$MAX_WINDOW_MINUTES
    [[ -n "$COUNT_PATTERN" ]] && window_max=$MAX_AGO_MINUTES
    [[ "$WINDOW" =~ ^[0-9]{1,5}$ ]] && (( 10#$WINDOW >= 1 && 10#$WINDOW <= window_max )) || refuse "window_minutes is 1 to ${window_max} here"
    WINDOW=$((10#$WINDOW))
fi
# A window is asked for by either integer, or by a marker; what was left out
# takes its default: ending now, an hour long.
WINDOWED=0
WINDOW_START=""
WINDOW_END=""
if [[ "$AGO" != "-" || "$WINDOW" != "-" || -n "$COUNT_PATTERN" ]]; then
    WINDOWED=1
    [[ "$AGO" != "-" ]] || AGO=0
    [[ "$WINDOW" != "-" ]] || WINDOW=$MAX_WINDOW_MINUTES
    NOW="$(date -u +%s)"
    WINDOW_END=$(( NOW - AGO * 60 ))
    WINDOW_START=$(( WINDOW_END - WINDOW * 60 ))
fi

# postgresql is the packaging's umbrella unit, a oneshot /bin/true that never
# writes a journal line: the database runs as a cluster unit
# (postgresql@16-main.service). The ACTIVE cluster is read, else the newest
# one systemd has loaded — the rule restart_unit.sh applies to php-fpm — and
# the umbrella only when there is no cluster unit at all. list-units, not
# list-unit-files: a cluster is an instance of a template, not a unit file.
if [[ "$UNIT" == "postgresql" ]]; then
    SERVICE="$(run systemctl list-units 'postgresql@*.service' --state=active --plain --no-legend --no-pager | awk 'NR==1 {print $1}')"
    if [[ -z "$SERVICE" ]]; then
        SERVICE="$(run systemctl list-units 'postgresql@*.service' --all --plain --no-legend --no-pager | awk '{print $1}' | sort -V | tail -n 1)"
    fi
    [[ "$SERVICE" =~ ^postgresql@[A-Za-z0-9._-]+\.service$ ]] || SERVICE="postgresql.service"
else
    SERVICE="${UNIT}.service"
fi

# ---------------------------------------------------------------------------
# What systemd says about the unit. ExecMainStatus is the number that answers
# "why did it fail" more often than the journal does: 1 is the unit's own
# error, 137 is a SIGKILL (the OOM killer), and Result names the kind.
# ---------------------------------------------------------------------------
show_value() {
    local prop="$1" v
    v="$(run systemctl show -p "$prop" --value "$SERVICE")" || { printf 'unknown'; return; }
    [[ -n "$v" ]] && printf '%s' "$v" || printf 'unknown'
}

LOAD_STATE="$(show_value LoadState)"
ACTIVE_STATE="$(show_value ActiveState)"
SUB_STATE="$(show_value SubState)"
RESULT="$(show_value Result)"
EXIT_STATUS="$(show_value ExecMainStatus)"
# A timestamp is the one compiled fact carrying spaces, so it never reaches the
# object as text: it is converted to seconds here, or it is unknown.
LAST_RUN="$(show_value ExecMainExitTimestamp)"
LAST_RUN_UNIX=""
if [[ "$LAST_RUN" != "unknown" && -n "$LAST_RUN" ]]; then
    LAST_RUN_UNIX="$(run date -u -d "$LAST_RUN" +%s)" || LAST_RUN_UNIX=""
fi

# ---------------------------------------------------------------------------
# The journal. Hostile text, handled as such: drop control characters and
# invalid UTF-8, escape what JSON needs, cap the line and cap the count.
# ---------------------------------------------------------------------------
# Prints "<count>:<json array>". The count comes back beside the array because
# this runs in a subshell to be captured, and because counting separators in
# the finished array would count any a journal line happened to contain.
emit_lines() {
    local raw n=0 first=1 line
    if [[ "$LOAD_STATE" == "unknown" ]]; then printf '0:[]'; return; fi
    if (( WINDOWED )); then
        # A count returns no line.
        [[ -z "$COUNT_PATTERN" ]] || { printf '0:[]'; return; }
        # The first lines of the window; journalctl's own "-- ... --" notes
        # (no entries, a boot) are not lines of the unit.
        raw="$(run journalctl -u "$SERVICE" --since="@${WINDOW_START}" --until="@${WINDOW_END}" --no-pager -o short-iso \
            | grep -v '^-- ' | head -n "$LINES")"
    else
        raw="$(run journalctl -u "$SERVICE" -n "$LINES" --no-pager -o short-iso)" || { printf '0:[]'; return; }
    fi
    [[ -n "$raw" ]] || { printf '0:[]'; return; }
    # iconv drops invalid UTF-8 where it exists; where it does not, tr keeps
    # the object valid by dropping everything outside printable ASCII.
    if command -v iconv >/dev/null 2>&1; then
        raw="$(printf '%s\n' "$raw" | iconv -f UTF-8 -t UTF-8 -c)"
    else
        raw="$(printf '%s\n' "$raw" | tr -cd '\11\12\15\40-\176')"
    fi
    local out='['
    while IFS= read -r line; do
        (( n < LINES )) || break
        # A tab becomes a space and every other control character goes. JSON
        # forbids an unescaped control character inside a string, and a raw tab
        # from a journal line is exactly the byte that would make this object
        # unparseable on the plane — dropping the tab outright would run words
        # together, so it becomes the space it was standing in for.
        line="$(printf '%s' "$line" | tr '\011' ' ' | tr -d '\000-\037\177')"
        line="${line//\\/\\\\}"
        line="${line//\"/\\\"}"
        line="${line:0:$MAX_LINE_CHARS}"
        (( first )) || out+=','
        first=0
        out+="\"$line\""
        n=$((n+1))
    done <<< "$raw"
    out+=']'
    printf '%s:%s' "$n" "$out"
}

EMITTED="$(emit_lines)"
LINES_RETURNED="${EMITTED%%:*}"
JOURNAL="${EMITTED#*:}"
[[ "$LINES_RETURNED" =~ ^[0-9]+$ ]] || LINES_RETURNED=0

# How many lines the whole window holds, and how many of them the marker
# matches. Numbers, or unknown when the journal could not be read to the end
# in time: a count cut short is not a count.
WINDOW_LINES=""
COUNT_MATCHES=""
if (( WINDOWED )) && [[ "$LOAD_STATE" != "unknown" ]]; then
    # The subshell leaves with journalctl's own status, so a journal that
    # could not be read is told from one that holds no matching line.
    WINDOW_LINES="$(run journalctl -u "$SERVICE" --since="@${WINDOW_START}" --until="@${WINDOW_END}" --no-pager -o cat \
        | grep -vc '^-- '; exit "${PIPESTATUS[0]}")" || WINDOW_LINES=""
    if [[ -n "$COUNT_PATTERN" ]]; then
        COUNT_MATCHES="$(run journalctl -u "$SERVICE" --since="@${WINDOW_START}" --until="@${WINDOW_END}" --no-pager -o cat \
            | grep -Ec -- "$COUNT_PATTERN"; exit "${PIPESTATUS[0]}")" || COUNT_MATCHES=""
    fi
fi

# ---------------------------------------------------------------------------
# The object. One line, every key, in this order.
# ---------------------------------------------------------------------------
printf '{'
printf '"unit":%s,' "$(json_safe "$SERVICE")"
printf '"load_state":%s,' "$(json_safe "$LOAD_STATE")"
printf '"active_state":%s,' "$(json_safe "$ACTIVE_STATE")"
printf '"sub_state":%s,' "$(json_safe "$SUB_STATE")"
printf '"result":%s,' "$(json_safe "$RESULT")"
printf '"exit_status":%s,' "$(json_num_or_unknown "$EXIT_STATUS")"
printf '"last_run_unix":%s,' "$(json_num_or_unknown "${LAST_RUN_UNIX:-}")"
printf '"lines_requested":%s,' "$LINES"
printf '"lines_returned":%s,' "$LINES_RETURNED"
printf '"journal":%s,' "$JOURNAL"
if (( WINDOWED )); then
    printf '"window":{"start_unix":%s,"end_unix":%s,"lines":%s},' "$WINDOW_START" "$WINDOW_END" "$(json_num_or_unknown "$WINDOW_LINES")"
else
    printf '"window":null,'
fi
if [[ -n "$COUNT_PATTERN" ]]; then
    printf '"count":{"marker":%s,"matches":%s}' "$(json_safe "$COUNT")" "$(json_num_or_unknown "$COUNT_MATCHES")"
else
    printf '"count":null'
fi
printf '}\n'
exit 0
