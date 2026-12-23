#!/bin/bash
# @joinery-test
# name: restore_lock_room
# tier: db
# env: dev-only
# needs: []
# timeout: 120
# covers: [public_html/tests/lib/scratch_databases.sh, maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh, maintenance_scripts/sysadmin_tools/_memory_plan.sh, maintenance_scripts/install_tools/_config_value.php]
#
# The smallest site container has room for a restore's locks.
#
# restore_database.sh drops the old schema in one statement, which holds a lock
# on every table, index, constraint and default in it. PostgreSQL's room for
# locks shrinks with its connections, and a container's connections follow its
# memory (tune_postgres_memory.sh). So, on a PostgreSQL of this gate's own, set
# to what the tuner writes for the smallest container:
#
#   * this site's whole schema is dropped while as many locks again are held:
#     the schema can double before a restore runs out;
#   * with PostgreSQL's packaged max_locks_per_transaction the same fails, so
#     the setting is what makes the room.
#
# When the first check fails, the schema has outgrown the figure: raise
# LOCKS_PER_TRANSACTION in tune_postgres_memory.sh.
#
# The site's database is only read (pg_dump -s). Runs unprivileged: PostgreSQL
# refuses to start as root.

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TUNER="$ROOT/maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh"
CONFIG="$ROOT/config/Globalvars_site.php"
passed=0; failed=0
pass() { echo "  PASS: $1"; passed=$((passed+1)); }
fail() { echo "  FAIL: $1"; [ -n "${2:-}" ] && echo "        $2"; failed=$((failed+1)); }
chk() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1" "got '$2', want '$3'"; fi; }
finish() { echo; echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"; [ $failed -eq 0 ]; exit $?; }

if [ "$(id -u)" = "0" ]; then echo "  SKIP: run unprivileged - PostgreSQL does not start as root"; finish; fi
BIN="$(ls -d /usr/lib/postgresql/*/bin 2>/dev/null | sort -V | tail -1)"
if [ -z "$BIN" ] || [ ! -x "$BIN/initdb" ]; then echo "  SKIP: no PostgreSQL server programs on this machine"; finish; fi
if [ ! -f "$CONFIG" ]; then echo "  SKIP: no site configuration, so no schema to load"; finish; fi

# A short path: a socket's is at most 107 bytes. On disk, not in /tmp: two
# servers take some 150 MB, and /tmp is memory with a limit for each user. The
# name carries this process's id, so what a killed run left behind is known by it.
# shellcheck source=/dev/null
. "$ROOT/public_html/tests/lib/scratch_databases.sh"
BASE=/var/tmp/jy_lock_room_
stop_and_remove() { # $1 = a directory of this gate's
    local file data
    for file in "${1:?}"/*/postmaster.pid; do
        [ -f "$file" ] || continue
        data="$(dirname "$file")"
        # pg_ctl signals whatever process holds the number in the file. A
        # PostgreSQL server works in its data folder; anything else that has
        # been given a dead server's number does not.
        [ "$(readlink "/proc/$(head -n 1 "$file")/cwd")" = "$data" ] || continue
        "$BIN/pg_ctl" -D "$data" -m immediate -w -t 20 stop >/dev/null 2>&1
    done
    rm -rf "${1:?}"
}
for left in "$BASE"[0-9]*; do
    [ -d "$left" ] && [ -O "$left" ] && scratch_process_is_gone "${left#"$BASE"}" && stop_and_remove "$left"
done
W="${BASE}$$"
mkdir -m 700 "$W" || { fail "a scratch directory" "$W"; finish; }
trap 'stop_and_remove "$W"' EXIT

value() { php "$ROOT/maintenance_scripts/install_tools/_config_value.php" "$CONFIG" "$1" 2>/dev/null; }
# A private test copy is told its database in JOINERY_TEST_DBNAME; its
# configuration holds no name to read.
if ! PGPASSWORD="$(value dbpassword)" pg_dump -U "$(value dbusername)" -d "${JOINERY_TEST_DBNAME:-$(value dbname)}" -s --no-owner --no-acl > "$W/schema.sql" 2> "$W/dump.err"; then
    fail "this site's schema is read" "$(head -1 "$W/dump.err")"; finish
fi
tables="$(grep -c '^CREATE TABLE ' "$W/schema.sql")"
chk "this site's schema is read ($tables tables)" "$([ "$tables" -gt 100 ] && echo yes || echo no)" "yes"

# 256 MB: the least memory a site is sized for, and the fewest connections.
bash "$TUNER" --dry-run --ram-mb=256 2>/dev/null | grep -E '^[a-z_]+ = ' > "$W/tuned.conf"
chk "the tuner's settings for 256 MB name the connections and the locks" \
    "$(grep -c -E '^(max_connections|max_locks_per_transaction) = [0-9]+$' "$W/tuned.conf")" "2"

unset PGPASSWORD PGDATABASE PGOPTIONS PGSERVICE
export PGHOST="$W" PGUSER=postgres
q() { psql -p "$PORT" -d postgres -XqAt -v ON_ERROR_STOP=1 "$@"; }

# $1 = a name, $2 = the port (its socket's name; no network), $3 = more settings
start_server() {
    "$BIN/initdb" -D "$W/$1" -U postgres -A trust -E UTF8 --locale=C --no-sync > "$W/$1.log" 2>&1 || return 1
    { echo "port = $2"; echo "listen_addresses = ''"; echo "unix_socket_directories = '$W'"; echo "fsync = off"
      cat "$W/tuned.conf"; echo "$3"; } >> "$W/$1/postgresql.conf"
    "$BIN/pg_ctl" -D "$W/$1" -l "$W/$1.log" -w -t 30 start > /dev/null 2>&1 || return 1
    PORT="$2" q -f "$W/schema.sql" > /dev/null 2> "$W/$1.load"
}
start_server tuned 5901 "" & tuned=$!
start_server packaged 5902 "max_locks_per_transaction = 64" & packaged=$!
wait "$tuned"; tuned=$?
wait "$packaged"; packaged=$?
said() { tail -q -n 2 "$W/$1.log" "$W/$1.load" 2>/dev/null | sed 's/^/        /'; }   # why one did not
chk "a PostgreSQL with the tuner's settings starts and takes the schema" "$tuned" "0"
[ "$tuned" = 0 ] || said tuned
chk "so does one with the packaged locks" "$packaged" "0"
[ "$packaged" = 0 ] || said packaged
[ "$tuned" = 0 ] && [ "$packaged" = 0 ] || finish

# The drop restore_database.sh makes, undone after its locks are counted.
locks="$(PORT=5901 q -c "SET client_min_messages = error" -c "BEGIN" -c "DROP SCHEMA public CASCADE" \
    -c "SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid()" -c "ROLLBACK" 2>&1 | tail -1)"
chk "the drop holds a lock on more than every table ($locks locks)" "$([[ "$locks" =~ ^[0-9]+$ ]] && [ "$locks" -gt "$tables" ] && echo yes || echo no)" "yes"
[[ "$locks" =~ ^[0-9]+$ ]] || finish

drop_beside_as_many() { # $1 = the port; the last line psql says
    PORT="$1" q -c "SET client_min_messages = error" -c "BEGIN" \
        -c "SELECT count(pg_advisory_xact_lock(n)) FROM generate_series(1, $locks) n" \
        -c "DROP SCHEMA public CASCADE" -c "SELECT 'dropped'" -c "ROLLBACK" 2>&1 | grep -E '^dropped$|out of shared memory' | sed 's/.*out of shared memory.*/out of shared memory/' | head -1
}
chk "the smallest container drops the schema while $locks more locks are held" "$(drop_beside_as_many 5901)" "dropped"
chk "with PostgreSQL's packaged locks the same fails, so the setting makes the room" "$(drop_beside_as_many 5902)" "out of shared memory"

finish
