# scratch_databases.sh - drops the databases and roles a KILLED gate left behind.
# Sourced by the shell gates that make their own; never run alone.
#
#   . "$ROOT/public_html/tests/lib/scratch_databases.sh"
#   reclaim_scratch_databases jt_kf_src jt_kf_dst
#
# A gate names each database for itself plus its own process id (jt_kf_src_4711)
# and drops it in its exit trap, which a SIGKILL skips. At its next start the
# gate names its own bases here, and every database of exactly that shape whose
# process is gone is dropped. A live process's database is never touched, nor
# one of any other name. The PHP suites' databases are the harness's
# (harness_reclaim_scratch_databases()): a gate's belong to the role the gate
# connects as, which the site's role may not drop.
#
# Connects as ${PGUSER:-postgres}, as the gates do.
#
# Version: 1.0

# True only when the kernel says there is no such process. Another user's
# process answers "not permitted", which is a live one, and /proc is not asked:
# it can be hidden.
scratch_process_is_gone() {
    local said
    said="$(LC_ALL=C; kill -0 "$1" 2>&1)" && return 1
    [[ "$said" == *"No such process"* ]]
}

# $1 = everything before the process id; the names the server lists come on
# stdin, one a line. Echoes those whose process is gone.
scratch_names_of_the_dead() {
    local base="$1" name pid
    while IFS= read -r name; do
        pid="${name#"${base}"}"
        [[ "$name" == "${base}${pid}" && "$pid" =~ ^[1-9][0-9]{0,9}$ ]] || continue
        scratch_process_is_gone "$pid" && printf '%s\n' "$name"
    done
    return 0
}

reclaim_scratch_databases() {
    local base name
    for base in "$@"; do
        while IFS= read -r name; do
            if dropdb -U "${PGUSER:-postgres}" --if-exists "$name" >/dev/null 2>&1; then
                echo "  reclaimed scratch database $name (a killed run's leftover)"
            else
                echo "  WARNING: could not reclaim scratch database $name" >&2
            fi
        done < <(psql -U "${PGUSER:-postgres}" -d postgres -XtAc \
            "SELECT datname FROM pg_database WHERE NOT datistemplate" 2>/dev/null | scratch_names_of_the_dead "${base}_")
    done
    return 0
}

# The same for roles. Each argument is everything before the process id,
# separator included ("jt_rt_role_", "Jt Rt Role "). Run it after the databases:
# a role that still owns something is not dropped.
reclaim_scratch_roles() {
    local base name
    for base in "$@"; do
        while IFS= read -r name; do
            if psql -U "${PGUSER:-postgres}" -d postgres -Xq -c "DROP ROLE IF EXISTS \"$name\"" >/dev/null 2>&1; then
                echo "  reclaimed scratch role $name (a killed run's leftover)"
            else
                echo "  WARNING: could not reclaim scratch role $name" >&2
            fi
        done < <(psql -U "${PGUSER:-postgres}" -d postgres -XtAc "SELECT rolname FROM pg_roles" 2>/dev/null \
            | scratch_names_of_the_dead "$base")
    done
    return 0
}
