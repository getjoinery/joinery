#!/usr/bin/env bash
#
# disk_usage.sh - where the space went, as ONE JSON object on stdout: the
# filesystem's own figures, the site tree's biggest directories to depth two,
# and the machine directories that are usually the answer when a site tree is
# not.
#
# Version: 1.6 - /var/lib/containerd named: where a Docker host keeps its images, tens of GB that showed only as other
# Version: 1.5 - one overall budget for the walks (WALK_BUDGET): once it is spent every figure not yet
#                read answers unknown and the object still closes, where the agent's limit for the
#                word would have ended the script and lost the whole answer on the machine whose
#                disk is the question.
# Version: 1.4 - data_root.image: the space a file-backed data root's image holds on the main disk, beside
#                the figures for what is used inside it, so /srv no longer reads as that much data. The
#                machine directories name /var/lib's usual folders (the platform's own, the package
#                manager's, the mail filter's, the two build folders) and var_lib_other_bytes is what
#                /var/lib holds outside every named one. No folder is read for names.
# Version: 1.3 - the machine directories cover the whole main disk: the system's own folders (/usr, /boot,
#                /var/lib), the folders people leave things in (/root, /home, /opt, /var/www, /var/tmp,
#                /var/spool, /snap) and /srv, where a file-backed data root's image is. A main disk
#                that is fuller than its site and data explain could not be read from this word.
# Version: 1.2 - /var/lib/containers joins the machine directories: the site container engine's own default
#                storage (specs/site_container_engine.md WP3), where it keeps its data off a data root.
# Version: 1.1 - data_root: on a host with a data root (/srv/joinery, specs/one_data_root.md),
#                its own figures and its biggest directories to depth three. A site's folders
#                and Postgres are bind mounts of it, so the -x walk of the site tree stops at
#                them; this is where their space shows. "none" on a host without one.
# Version: 1.0 - the disk_usage observe word of
#                specs/disk_headroom_and_unit_diagnosis.md § 11. The agent runs
#                this file, verified against the release manifest, with no argv
#                and no stdin.
#
# THE CONTRACT, which tests/integration/disk_usage_gate.sh pins:
#
#   - It takes NOTHING. The site tree comes from this file's own location and
#     the machine directories are a compiled list. A caller cannot name a
#     directory, and there is no argument for a future edit to make
#     wire-supplied.
#   - SIZES ONLY. A directory name and a byte count. No file names, no file
#     counts, no modification times, no owners: "where did the space go" is
#     answerable without describing anyone's content, and this word answers
#     only that.
#   - Depth two, twenty entries. A tree with ten thousand directories reports
#     the twenty biggest of the two shallowest levels, so the object is bounded
#     by the script and never by the agent's output cap.
#   - Every path is reduced to [A-Za-z0-9._/@:-] and capped, so there is never
#     anything to escape and nothing a directory was named can break the JSON.
#   - /var/lib is accounted for by COMPILED NAMES and one remainder. Software
#     the owner installed keeps a folder there too, and its name would say what
#     else runs on the machine, so no folder under /var/lib is listed by
#     reading it. /home, /root, /opt, /srv, /var/www and /var/tmp stay one
#     figure each.
#   - The data root's image is the compiled /srv/joinery.img or nothing: two
#     figures about one file the platform made, never another backing file.
#   - -x, always: du never walks off the filesystem it started on. A bind mount
#     or a network mount under the tree is somebody else's disk and not this
#     figure's business. The data root is the one other disk reported, walked
#     from its own top, and only where it is mounted.
#   - READ ONLY, and deliberately polite: nice and ionice, because walking a
#     large tree on a small box is the one read in this vocabulary that costs
#     the machine something.
#   - A run that could not read everything says so (partial: true) rather than
#     reporting a total that is quietly too small.
#
# Runs on: anything with coreutils. Nothing here needs systemd.

set -u
export LC_ALL=C

DU_TIMEOUT=240          # seconds for one walk
# Seconds for every walk together. The agent ends the word at five minutes and
# an ended script answers nothing, so the script stops walking before that and
# says unknown for what it did not reach.
WALK_BUDGET=250
MAX_ENTRIES=20          # directories reported from the tree
MAX_PATH=200            # characters kept of any path
TREE_DEPTH=2
# The data root, where a host has one: depth three reaches sites/<site>/<folder>.
DATA_ROOT=/srv/joinery
DATA_ROOT_DEPTH=3
# The file a file-backed data root lives in. Compiled: no other backing file
# is ever reported.
DATA_ROOT_IMAGE=/srv/joinery.img

SITE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WEB_ROOT="$SITE_ROOT/public_html"
[[ -d "$WEB_ROOT" ]] || WEB_ROOT="/"

# THE COMPILED LIST. Where a machine's space goes when it is not the site: the
# logs, the database, the package caches, the backups the site keeps, and then
# the rest of the main disk by its top folders, so the totals account for it.
# -x keeps each walk on the disk it starts on: /var/lib does not count a
# database that lives on the data root, and /srv counts the data root's image
# file and not what is mounted from it. JobResultProcessor keeps forty.
#
# Every /var/lib/<name> here is one total and is taken off /var/lib's own to
# give var_lib_other_bytes. A name is added to this list by hand, never found.
MACHINE_DIRS=(
    /var/log
    /var/lib/postgresql
    /var/cache
    /var/backups
    /var/lib/docker
    /var/lib/containers
    /var/lib/containerd
    /var/lib/joinery
    /var/lib/joinery-jail
    /var/lib/joinery-package-fixes-build
    /var/lib/joinery-site-engine-build
    /var/lib/snapd
    /var/lib/apt
    /var/lib/dpkg
    /var/lib/rspamd
    /usr
    /boot
    /var/lib
    /var/www
    /var/spool
    /var/tmp
    /root
    /home
    /opt
    /srv
    /snap
)

safe_path() {
    local s="${1//[^A-Za-z0-9._\/@:-]/}"
    printf '%s' "${s:0:$MAX_PATH}"
}
json_path() { printf '"%s"' "$(safe_path "$1")"; }
json_num_or_unknown() {
    if [[ "${1:-}" =~ ^[0-9]+$ ]]; then printf '%s' "$1"; else printf '"unknown"'; fi
}

# Polite by construction: a du over tens of gigabytes should never be the
# reason a site got slow while somebody was diagnosing why it was full.
du_run() {  # TARGET [DEPTH] [held: the blocks held on disk, not the length]
    local target="$1" depth="${2:-}" nice_cmd=(nice -n 19) limit
    command -v ionice >/dev/null 2>&1 && nice_cmd=(ionice -c 3 nice -n 19)
    # What is left of the budget, and never more than one walk's own limit.
    # SECONDS counts from the script's start, in every subshell too. Nothing
    # left: no walk, no output, and the caller reads that as unknown.
    limit=$((WALK_BUDGET - SECONDS))
    (( limit > 0 )) || return 124
    (( limit <= DU_TIMEOUT )) || limit=$DU_TIMEOUT
    if [[ "${3:-}" == held ]]; then
        timeout "$limit" "${nice_cmd[@]}" du -x -B1 -s "$target" 2>/dev/null
    elif [[ -n "$depth" ]]; then
        timeout "$limit" "${nice_cmd[@]}" du -x -b --max-depth="$depth" "$target" 2>/dev/null
    else
        timeout "$limit" "${nice_cmd[@]}" du -x -b -s "$target" 2>/dev/null
    fi
}

# ---------------------------------------------------------------------------
# The filesystem, from df — the same figures host_report carries, repeated here
# on purpose so one answer explains itself without a second word.
# ---------------------------------------------------------------------------
emit_filesystem() {  # PATH
    local line used total avail
    line="$(timeout 10 df -B1 --output=used,size,avail "$1" 2>/dev/null | tail -n 1)"
    read -r used total avail <<< "$line"
    printf '{"path":%s,"used_bytes":%s,"total_bytes":%s,"avail_bytes":%s}' \
        "$(json_path "$1")" \
        "$(json_num_or_unknown "${used:-}")" "$(json_num_or_unknown "${total:-}")" \
        "$(json_num_or_unknown "${avail:-}")"
}

# ---------------------------------------------------------------------------
# A tree: its own total, and its biggest directories to DEPTH, with paths
# relative to the tree so the object never repeats its root.
# ---------------------------------------------------------------------------
emit_tree() {  # ROOT DEPTH
    local root="$1" out rc total entries n=0 first=1 bytes path rel
    out="$(du_run "$root" "$2")"; rc=$?
    if [[ -z "$out" ]]; then
        printf '{"path":%s,"total_bytes":"unknown","partial":true,"entries":[]}' "$(json_path "$root")"
        return
    fi
    total="$(printf '%s\n' "$out" | awk -v r="$root" -F'\t' '$2==r {print $1; exit}')"
    printf '{"path":%s,' "$(json_path "$root")"
    printf '"total_bytes":%s,' "$(json_num_or_unknown "${total:-}")"
    printf '"partial":%s,' "$( (( rc == 0 )) && printf 'false' || printf 'true' )"
    printf '"entries":['
    entries="$(printf '%s\n' "$out" | awk -v r="$root" -F'\t' '$2!=r' | sort -t$'\t' -k1,1nr)"
    while IFS=$'\t' read -r bytes path; do
        [[ -n "$path" ]] || continue
        (( n < MAX_ENTRIES )) || break
        rel="${path#"$root"/}"
        (( first )) || printf ','
        first=0
        printf '{"path":%s,"bytes":%s}' "$(json_path "$rel")" "$(json_num_or_unknown "$bytes")"
        n=$((n+1))
    done <<< "$entries"
    printf ']}'
}

# ---------------------------------------------------------------------------
# The data root's image: what a file-backed data root holds on the main disk.
# The file is allocated whole, so /srv reads as its full size however little
# is used inside it; the two figures side by side say which it is. Only where
# a loop device is attached to the compiled path, which is how the platform
# mounts one; any other backing answers "none". Blocks held, not the file's
# length: a sparse image is reported as what it really takes.
# ---------------------------------------------------------------------------
emit_data_root_image() {
    local out bytes
    if [[ -z "$(timeout 10 losetup -n -O NAME -j "$DATA_ROOT_IMAGE" 2>/dev/null)" ]]; then
        printf '"none"'
        return
    fi
    out="$(du_run "$DATA_ROOT_IMAGE" "" held)"
    bytes="$(printf '%s\n' "$out" | awk -F'\t' 'NR==1 {print $1}')"
    printf '{"path":%s,"allocated_bytes":%s}' "$(json_path "$DATA_ROOT_IMAGE")" "$(json_num_or_unknown "${bytes:-}")"
}

# ---------------------------------------------------------------------------
# The data root, where it is mounted: its figures, its tree and its image.
# "none" where this host has none mounted, which is an answer too.
# ---------------------------------------------------------------------------
emit_data_root() {
    if ! timeout 10 findmnt -n --mountpoint "$DATA_ROOT" >/dev/null 2>&1; then
        printf '"none"'
        return
    fi
    printf '{"filesystem":%s,' "$(emit_filesystem "$DATA_ROOT")"
    printf '"tree":%s,' "$(emit_tree "$DATA_ROOT" "$DATA_ROOT_DEPTH")"
    printf '"image":%s,' "$(emit_data_root_image)"
    printf '"depth":%s}' "$DATA_ROOT_DEPTH"
}

# ---------------------------------------------------------------------------
# The machine directories, one total each. A directory that is not there is
# absent, which is an answer; one that could not be read is unknown, which is
# a different answer.
#
# Then what /var/lib holds outside every folder named here: its own total less
# each named /var/lib/<name> that is on /var/lib's own disk. A named folder
# that is a mount point (a database kept on the data root) is not in /var/lib's
# -x total, so it is not taken off. "unknown" when any figure it needs is,
# "absent" where there is no /var/lib.
# ---------------------------------------------------------------------------
emit_machine_and_var_lib_other() {
    local dir out bytes first=1 total="" named=0 known=1
    printf '"machine":['
    for dir in "${MACHINE_DIRS[@]}"; do
        (( first )) || printf ','
        first=0
        if [[ ! -d "$dir" ]]; then
            printf '{"path":%s,"bytes":"absent"}' "$(json_path "$dir")"
            continue
        fi
        out="$(du_run "$dir")"
        bytes="$(printf '%s\n' "$out" | awk -F'\t' 'NR==1 {print $1}')"
        printf '{"path":%s,"bytes":%s}' "$(json_path "$dir")" "$(json_num_or_unknown "${bytes:-}")"
        if [[ "$dir" == /var/lib ]]; then
            total="$bytes"
        elif [[ "$dir" == /var/lib/* ]] && ! timeout 10 findmnt -n --mountpoint "$dir" >/dev/null 2>&1; then
            if [[ "$bytes" =~ ^[0-9]+$ ]]; then named=$((named + bytes)); else known=0; fi
        fi
    done
    printf '],"var_lib_other_bytes":'
    if [[ ! -d /var/lib ]]; then
        printf '"absent"'
    elif (( known )) && [[ "$total" =~ ^[0-9]+$ ]] && (( total >= named )); then
        printf '%s' "$((total - named))"
    else
        printf '"unknown"'
    fi
}

# ---------------------------------------------------------------------------
# The object. One line, every key, in this order.
# ---------------------------------------------------------------------------
printf '{'
printf '"filesystem":%s,' "$(emit_filesystem "$WEB_ROOT")"
printf '"tree":%s,' "$(emit_tree "$SITE_ROOT" "$TREE_DEPTH")"
printf '"data_root":%s,' "$(emit_data_root)"
printf '%s,' "$(emit_machine_and_var_lib_other)"
printf '"depth":%s,' "$TREE_DEPTH"
printf '"max_entries":%s,' "$MAX_ENTRIES"
printf '"generated_at":%s' "$(date -u +%s)"
printf '}\n'
exit 0
