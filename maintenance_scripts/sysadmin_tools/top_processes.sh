#!/usr/bin/env bash
#
# top_processes.sh - what the top_processes agent word carries: what is using
# this machine's processor and memory right now, and what the kernel killed
# for want of memory lately, as one JSON object on stdout.
#
# Usage: bash top_processes.sh          (no arguments)
#
# Version: 1.1 - a process that ends while it is being read no longer writes an error into the answer;
#   after the argument check the error stream is closed off, so no command can write into the answer
# Version: 1.0 - the top_processes word (specs/agent_recipes_and_vocabulary.md, the 2026-12-18 entry)
#
# The question it answers is "why is this machine busy". On 2026-12-18 the
# publishing box sat at a load of 1.7 on one processor for hours and the
# kernel killed three processes for memory; SSH is off there, and no word
# could name the program or the killed processes.
#
#   {"read":true,"container":BOOL,"cpus":N,"load":[N,N,N],"window_ms":N,
#    "cpu":{"user_pct":N,"system_pct":N,"iowait_pct":N,"steal_pct":N,"idle_pct":N},
#    "memory":{"total_kb":N,"available_kb":N,"swap_total_kb":N,"swap_free_kb":N},
#    "by_cpu":[ROW],"by_memory":[ROW],"units":[{"unit":NAME,"cpu_pct":N}],
#    "oom":{"read":true,"days":7,"count":N,"kills":[{"at":UNIX,"name":NAME,"unit":NAME,"rss_kb":N}]}
#          | {"read":false},
#    "generated_at":UNIX}
#   ROW = {"name":NAME,"user":NAME,"unit":NAME,"cpu_pct":N,"rss_kb":N,"age_seconds":N}
#   {"read":false,"reason":"unreadable","generated_at":UNIX}
#
# The processor is measured over one window of WINDOW_SECONDS: every process
# and every systemd unit is read, the script waits, and reads them again.
# cpu_pct is a share of ONE processor over that window, so a program on two
# processors can read 200. by_cpu is the MAX_ROWS processes that used the most
# processor in the window, by_memory the MAX_ROWS holding the most memory.
# units is the MAX_UNITS systemd units (a service or a scope, with everything
# under it) that used the most: a compile is hundreds of short processes, and
# its unit is what names it. cpu says where the whole machine's processor time
# went: steal is time the machine's own host gave to someone else, iowait is
# time spent waiting on the disk, which is what a machine out of memory does.
#
# name is the program's own short name as the kernel keeps it (15 characters
# at most), never its command line. user is the account's name when it is a
# system account (a number below 1000), and otherwise "uid N". unit is the
# systemd unit the process runs under, "-" for none. A login session is
# "session.scope", without its number: the number counts logins since boot and
# would tie one person's programs into one sitting.
#
# oom is the kernel's own record of the processes it killed for memory in the
# last OOM_DAYS days: how many, and the last MAX_KILLS with when, the
# program's short name, its unit and the memory it held.
#
# What never leaves: a command line or an argument (a program's arguments can
# hold a password, a file name or an address, and /proc/PID/cmdline is never
# opened); an environment; a working directory or an open file; a process
# number; the name of an account a person signs in with; any other line of
# the journal. Every name is cut to a short safe set of characters before it
# is printed.
#
# Inside a container /proc is the container's own, so the processes are the
# container's; the kernel's kill record is its host's and is not read there.
#
# Reads only. The paths below can be pointed elsewhere by a test, and only
# when this is not root.

set -u
MAX_ROWS=10
MAX_UNITS=5
MAX_KILLS=10
WINDOW_SECONDS=3
OOM_DAYS=7
CMD_TIMEOUT=20

PROC_A="/proc"; PROC_B="/proc"
CGROUP_A="/sys/fs/cgroup"; CGROUP_B="/sys/fs/cgroup"
PASSWD="/etc/passwd"
CONTAINER_MARKS=(/.dockerenv /run/.containerenv)
FIX=""
if [[ "$(id -u)" != "0" && -n "${TOP_PROCESSES_FIXTURE:-}" ]]; then
    FIX="${TOP_PROCESSES_FIXTURE%/}"
    PROC_A="$FIX/a/proc"; PROC_B="$FIX/b/proc"
    CGROUP_A="$FIX/a/cgroup"; CGROUP_B="$FIX/b/cgroup"
    PASSWD="$FIX/passwd"
    CONTAINER_MARKS=("$FIX/dockerenv" "$FIX/containerenv")
fi
# This script's own process is left out of the lists: on a one-processor
# machine it would otherwise be in the top rows of every answer.
SELF="$$"
[[ -n "$FIX" ]] && { SELF=""; read -r SELF 2>/dev/null < "$FIX/self"; }

now="$(date -u +%s)"
if [[ $# -ne 0 ]]; then
    echo "Usage: bash top_processes.sh (no arguments)" >&2
    exit 2
fi
# From here on nothing but the answer leaves this script. The agent carries the
# error stream beside the answer, so one stray message from any command below
# would break the JSON the plane reads.
exec 2>/dev/null
if [[ ! -r "$PROC_A/stat" || ! -r "$PROC_A/uptime" ]]; then
    printf '{"read":false,"reason":"unreadable","generated_at":%s}\n' "$now"
    exit 0
fi

container=false
for mark in "${CONTAINER_MARKS[@]}"; do
    [[ -e "$mark" ]] && container=true
done

TCK="$(getconf CLK_TCK 2>/dev/null)";  [[ "$TCK" =~ ^[1-9][0-9]{0,5}$ ]] || TCK=100
PAGE_KB="$(getconf PAGESIZE 2>/dev/null)"
[[ "$PAGE_KB" =~ ^[1-9][0-9]{3,8}$ ]] && PAGE_KB=$((PAGE_KB / 1024)) || PAGE_KB=4

num() { [[ "${1:-}" =~ ^[0-9]{1,15}$ ]] && printf '%s' "$((10#$1))" || printf '0'; }
now_ms() { [[ -n "$FIX" ]] && { printf '%s' "${FIX_MS:-0}"; return; }; date +%s%3N; }

# A program's short name, an account's or a unit's, cut to a safe set: nothing
# that could end a JSON string or be read as markup is ever printed.
safe_name() {  # TEXT MAXLEN
    local v="${1//[^A-Za-z0-9_.:\/+@-]/?}"
    v="${v:0:$2}"
    printf '%s' "${v:-?}"
}

# The systemd unit a cgroup path sits under: its outermost service or scope.
unit_of() {  # PATH
    local -a parts
    local part
    IFS=/ read -r -a parts <<< "$1"
    for part in "${parts[@]}"; do
        if [[ "$part" == *.service || "$part" == *.scope ]]; then
            [[ "$part" =~ ^session-[0-9]+\.scope$ ]] && part="session.scope"
            part="${part//[^A-Za-z0-9_.@:-]/?}"
            printf '%s' "${part:0:80}"
            return
        fi
    done
    printf '%s' "-"
}

# How long the machine has been up, in clock ticks.
uptime_ticks() {  # PROCDIR
    local up=""
    read -r up _ 2>/dev/null < "$1/uptime"
    [[ "$up" =~ ^([0-9]{1,12})\.([0-9]{2})$ ]] || { printf '0'; return; }
    printf '%s' "$(( BASH_REMATCH[1] * TCK + 10#${BASH_REMATCH[2]} * TCK / 100 ))"
}

# The whole machine's processor time so far: user (with nice), system (with
# interrupts), idle, iowait, steal.
cpu_totals() {  # PROCDIR
    local label u n s i w q sq st
    read -r label u n s i w q sq st _ 2>/dev/null < "$1/stat"
    printf '%s %s %s %s %s' "$(( $(num "${u:-}") + $(num "${n:-}") ))" \
        "$(( $(num "${s:-}") + $(num "${q:-}") + $(num "${sq:-}") ))" \
        "$(num "${i:-}")" "$(num "${w:-}")" "$(num "${st:-}")"
}

declare -A A_TICKS A_START B_NAME B_RSS B_START B_DELTA
# One pass over every process. /proc/PID/stat is "PID (NAME) STATE ...": the
# name may hold spaces, brackets and line ends, so the fields are counted from
# the LAST ") ". Of what follows, field 12 and 13 are the processor ticks used,
# 20 the start time and 22 the memory held, in pages.
scan_processes() {  # PROCDIR A|B
    local dir="$1" which="$2" f s pid rest name
    local -a fld
    for f in "$dir"/[0-9]*/stat; do
        s=""
        { IFS= read -r -d '' s < "$f"; } 2>/dev/null
        rest="${s##*) }"
        [[ -n "$s" && "$rest" != "$s" ]] || continue
        read -r -a fld <<< "$rest"
        [[ ${#fld[@]} -ge 22 && "${fld[11]}" =~ ^[0-9]{1,15}$ && "${fld[12]}" =~ ^[0-9]{1,15}$
            && "${fld[19]}" =~ ^[0-9]{1,15}$ && "${fld[21]}" =~ ^[0-9]{1,15}$ ]] || continue
        pid="${f%/stat}"; pid="${pid##*/}"
        [[ "$pid" != "$SELF" ]] || continue
        if [[ "$which" == "A" ]]; then
            A_TICKS[$pid]=$(( fld[11] + fld[12] ))
            A_START[$pid]="${fld[19]}"
        else
            name="${s#*(}"; name="${name%) *}"
            B_NAME[$pid]="$(safe_name "$name" 16)"
            B_RSS[$pid]=$(( fld[21] * PAGE_KB ))
            B_START[$pid]="${fld[19]}"
            B_DELTA[$pid]=$(( fld[11] + fld[12] ))
        fi
    done
}

declare -A UNIT_A UNIT_B
# One pass over every systemd unit's own count of the processor time it and
# everything under it has used (cgroup v2 cpu.stat, usage_usec).
scan_units() {  # CGROUPDIR A|B
    local dir="$1" which="$2" d k v unit
    [[ -d "$dir" ]] || return 0
    while IFS= read -r -d '' d; do
        unit="$(unit_of "${d##*/}")"
        while read -r k v; do
            if [[ "$k" == "usage_usec" && "$v" =~ ^[0-9]{1,18}$ ]]; then
                if [[ "$which" == "A" ]]; then
                    UNIT_A[$unit]=$(( ${UNIT_A[$unit]:-0} + v ))
                else
                    UNIT_B[$unit]=$(( ${UNIT_B[$unit]:-0} + v ))
                fi
                break
            fi
        done 2>/dev/null < "$d/cpu.stat"
    done < <(find "$dir" -mindepth 1 -maxdepth 6 -type d \( -name '*.service' -o -name '*.scope' \) -prune -print0 2>/dev/null)
}

# --- the first reading, the wait, the second reading ------------------------
FIX_MS=0
up_a="$(uptime_ticks "$PROC_A")"
read -r ca_user ca_sys ca_idle ca_wait ca_steal <<< "$(cpu_totals "$PROC_A")"
p_t0="$(now_ms)"; scan_processes "$PROC_A" A
u_t0="$(now_ms)"; scan_units "$CGROUP_A" A
if [[ -n "$FIX" ]]; then
    read -r FIX_MS 2>/dev/null < "$FIX/window_ms"
    [[ "${FIX_MS:-}" =~ ^[1-9][0-9]{0,6}$ ]] || FIX_MS=$((WINDOW_SECONDS * 1000))
else
    sleep "$WINDOW_SECONDS"
fi
read -r cb_user cb_sys cb_idle cb_wait cb_steal <<< "$(cpu_totals "$PROC_B")"
up_b="$(uptime_ticks "$PROC_B")"
p_t1="$(now_ms)"; scan_processes "$PROC_B" B
u_t1="$(now_ms)"; scan_units "$CGROUP_B" B
p_ms=$(( p_t1 - p_t0 )); [[ $p_ms -gt 0 ]] || p_ms=$((WINDOW_SECONDS * 1000))
u_ms=$(( u_t1 - u_t0 )); [[ $u_ms -gt 0 ]] || u_ms=$((WINDOW_SECONDS * 1000))

# What each process used in the window. One that was not there at the first
# reading counts whole only when it started after it: a process the first pass
# merely missed would otherwise show its whole life as three seconds' work.
for pid in "${!B_DELTA[@]}"; do
    if [[ -n "${A_TICKS[$pid]:-}" && "${A_START[$pid]}" == "${B_START[$pid]}" ]]; then
        d=$(( B_DELTA[$pid] - A_TICKS[$pid] ))
        [[ $d -ge 0 ]] || d=0
    elif [[ "${B_START[$pid]}" -gt "$up_a" ]]; then
        d="${B_DELTA[$pid]}"
    else
        d=0
    fi
    B_DELTA[$pid]="$d"
done

user_of() {  # PID
    local uid="" k v
    while read -r k v _; do
        [[ "$k" == "Uid:" ]] && { uid="$v"; break; }
    done 2>/dev/null < "$PROC_B/$1/status"
    [[ "$uid" =~ ^[0-9]{1,10}$ ]] || { printf '?'; return; }
    local name=""
    if [[ "$uid" -lt 1000 ]]; then
        name="$(awk -F: -v u="$uid" '$3 == u { print $1; exit }' "$PASSWD" 2>/dev/null)"
    fi
    if [[ "$name" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]]; then printf '%s' "$name"; else printf 'uid %s' "$uid"; fi
}

unit_of_process() {  # PID
    local line path=""
    while IFS= read -r line; do
        [[ "$line" == 0::* ]] && { path="${line#0::}"; break; }
    done 2>/dev/null < "$PROC_B/$1/cgroup"
    unit_of "$path"
}

row() {  # PID
    local pid="$1" age
    age=$(( (up_b - B_START[$pid]) / TCK )); [[ $age -ge 0 ]] || age=0
    printf '{"name":"%s","user":"%s","unit":"%s","cpu_pct":%d,"rss_kb":%d,"age_seconds":%d}' \
        "${B_NAME[$pid]}" "$(user_of "$pid")" "$(unit_of_process "$pid")" \
        "$(( B_DELTA[$pid] * 100000 / (TCK * p_ms) ))" "${B_RSS[$pid]}" "$age"
}

rows() {  # cpu|memory
    local out="" pid key
    while read -r key pid; do
        [[ -n "$pid" && "$key" -gt 0 ]] || continue
        out+="${out:+,}$(row "$pid")"
    done < <(for pid in "${!B_DELTA[@]}"; do
                 if [[ "$1" == "cpu" ]]; then printf '%s %s\n' "${B_DELTA[$pid]}" "$pid"; else printf '%s %s\n' "${B_RSS[$pid]}" "$pid"; fi
             done | sort -k1,1nr -k2,2n | head -n "$MAX_ROWS")
    printf '%s' "$out"
}

units() {
    local out="" unit used
    while read -r used unit; do
        [[ -n "$unit" && "$used" -gt 0 ]] || continue
        out+="${out:+,}$(printf '{"unit":"%s","cpu_pct":%d}' "$unit" "$(( used / (u_ms * 10) ))")"
    done < <(for unit in "${!UNIT_B[@]}"; do
                 [[ -n "${UNIT_A[$unit]:-}" ]] || continue
                 printf '%s %s\n' "$(( UNIT_B[$unit] - UNIT_A[$unit] ))" "$unit"
             done | sort -k1,1nr -k2,2 | head -n "$MAX_UNITS")
    printf '%s' "$out"
}

# --- the whole machine ------------------------------------------------------
d_user=$(( cb_user - ca_user )); d_sys=$(( cb_sys - ca_sys )); d_idle=$(( cb_idle - ca_idle ))
d_wait=$(( cb_wait - ca_wait )); d_steal=$(( cb_steal - ca_steal ))
d_all=$(( d_user + d_sys + d_idle + d_wait + d_steal ))
pct() { [[ $d_all -gt 0 && $1 -ge 0 ]] && printf '%d' "$(( $1 * 100 / d_all ))" || printf '0'; }

cpus="$(getconf _NPROCESSORS_ONLN 2>/dev/null)"
[[ -n "$FIX" ]] && read -r cpus 2>/dev/null < "$FIX/cpus"
[[ "${cpus:-}" =~ ^[1-9][0-9]{0,4}$ ]] || cpus=0

l1=""; l5=""; l15=""
read -r l1 l5 l15 _ 2>/dev/null < "$PROC_B/loadavg"
for v in l1 l5 l15; do
    [[ "${!v}" =~ ^[0-9]{1,6}\.[0-9]{2}$ ]] || printf -v "$v" '0.00'
done

mem_total=0; mem_avail=0; swap_total=0; swap_free=0
while read -r k v _; do
    case "$k" in
        MemTotal:)     mem_total="$(num "$v")" ;;
        MemAvailable:) mem_avail="$(num "$v")" ;;
        SwapTotal:)    swap_total="$(num "$v")" ;;
        SwapFree:)     swap_free="$(num "$v")" ;;
    esac
done 2>/dev/null < "$PROC_B/meminfo"

# --- what the kernel killed for memory --------------------------------------
# The kernel says two lines for each: "oom-kill:...,task_memcg=PATH,task=NAME,
# pid=N,uid=N", then "Killed process N (NAME) total-vm:NkB, anon-rss:NkB, ...".
# Its own messages alone (_TRANSPORT=kernel), so no program's log line is read
# as one. Only when, the short name, the cgroup and the memory leave the line.
# NAME is the process's own choice, so the kill's process number is read from
# the END of the first line (",pid=N,uid=N"): a program named "x,pid=6262"
# cannot file its cgroup under another process. A cgroup is used by the one
# kill that follows it, so a reused process number never picks up an old one.
kernel_lines() {
    if [[ -n "$FIX" ]]; then
        cat "$FIX/journal" 2>/dev/null
    else
        timeout "$CMD_TIMEOUT" journalctl --system _TRANSPORT=kernel --since "$OOM_DAYS days ago" --no-pager -q -o short-unix 2>/dev/null
    fi
}
oom='{"read":false}'
if [[ "$container" == "false" ]]; then
    found="$(kernel_lines | awk -v max="$MAX_KILLS" '
        { ts = $1; sub(/\..*/, "", ts); if (ts !~ /^[0-9]+$/) next }
        /oom-kill:/ {
            cg = ""
            if (match($0, /task_memcg=[^,]*/)) cg = substr($0, RSTART + 11, RLENGTH - 11)
            if (match($0, /,pid=[0-9]+,uid=[0-9]+$/)) {
                p = substr($0, RSTART + 5, RLENGTH - 5); sub(/,uid=.*/, "", p)
                memcg[p] = cg
            }
            next
        }
        /Killed process [0-9]+ \(/ {
            match($0, /Killed process [0-9]+ \(/)
            p = substr($0, RSTART + 15, RLENGTH - 17)
            rest = substr($0, RSTART + RLENGTH)
            i = index(rest, ") total-vm:")
            if (!i) next
            name = substr(rest, 1, i - 1)
            gsub(/[^A-Za-z0-9_.:\/+@-]/, "?", name)
            if (name == "") name = "?"
            rss = "0"
            if (match(rest, /anon-rss:[0-9]+kB/)) rss = substr(rest, RSTART + 9, RLENGTH - 11)
            cg = memcg[p]
            delete memcg[p]
            gsub(/[^!-~]/, "?", cg)
            if (cg == "") cg = "-"
            n++
            line[n] = ts " " substr(name, 1, 16) " " rss " " cg
        }
        END { print "count " n + 0; for (i = n; i >= 1 && i > n - max; i--) print line[i] }
    '; echo "rc ${PIPESTATUS[0]}")"
    if [[ "$(tail -n 1 <<< "$found")" == "rc 0" ]]; then
        kills=""; count=0
        while read -r at name rss cg; do
            if [[ "$at" == "count" ]]; then count="$(num "$name")"; continue; fi
            [[ "$at" =~ ^[0-9]{1,12}$ ]] || continue
            kills+="${kills:+,}$(printf '{"at":%d,"name":"%s","unit":"%s","rss_kb":%d}' "$at" "$(safe_name "$name" 16)" "$(unit_of "$cg")" "$(num "$rss")")"
        done <<< "$(head -n -1 <<< "$found")"
        oom="$(printf '{"read":true,"days":%d,"count":%d,"kills":[%s]}' "$OOM_DAYS" "$count" "$kills")"
    fi
fi

printf '{"read":true,"container":%s,"cpus":%d,"load":[%s,%s,%s],"window_ms":%d,' "$container" "$cpus" "$l1" "$l5" "$l15" "$p_ms"
printf '"cpu":{"user_pct":%s,"system_pct":%s,"iowait_pct":%s,"steal_pct":%s,"idle_pct":%s},' \
    "$(pct "$d_user")" "$(pct "$d_sys")" "$(pct "$d_wait")" "$(pct "$d_steal")" "$(pct "$d_idle")"
printf '"memory":{"total_kb":%d,"available_kb":%d,"swap_total_kb":%d,"swap_free_kb":%d},' "$mem_total" "$mem_avail" "$swap_total" "$swap_free"
printf '"by_cpu":[%s],"by_memory":[%s],"units":[%s],"oom":%s,"generated_at":%s}\n' "$(rows cpu)" "$(rows memory)" "$(units)" "$oom" "$now"
