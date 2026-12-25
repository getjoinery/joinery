#!/bin/bash
# @joinery-test
# name: restore_roundtrip
# tier: db
# slow: true
# env: dev-only
# needs: []
# timeout: 180
# covers: [public_html/tests/lib/scratch_databases.sh, maintenance_scripts/sysadmin_tools/restore_database.sh, maintenance_scripts/sysadmin_tools/backup_database.sh, maintenance_scripts/sysadmin_tools/_dump_check.php, maintenance_scripts/install_tools/_pg_admin.sh, maintenance_scripts/install_tools/_config_value.php]
#
# The single restore engine (maintenance_scripts/sysadmin_tools/restore_database.sh)
# is the code every restore path now delegates to, yet nothing ever EXECUTED a
# restore before this gate. It exercises the whole contract against a real
# PostgreSQL on throwaway databases:
#
#   * encrypted backup -> restore with the right key -> row-count equality
#   * plaintext .sql.gz backup -> restore -> row-count equality
#   * wrong key  -> DECRYPT_FAILED marker, target database UNTOUCHED
#   * truncated  -> ARCHIVE_CORRUPT marker, target database UNTOUCHED
#   * plain .sql -> RESTORE_OK; a non-SQL file named .sql -> ARCHIVE_CORRUPT,
#     target UNTOUCHED (the pre-destroy shape check)
#   * mid-load failure AFTER the schema drop -> RESTORE_LOAD_FAILED + exit 6
#     (the one path allowed to modify the database and then fail)
#   * dump from a newer PostgreSQL -> RESTORE_SERVER_TOO_OLD, target UNTOUCHED
#   * dump granting to roles the server lacks -> each created without login
#     before the drop, grants loaded; one that cannot be created ->
#     RESTORE_ROLE_MISSING, target UNTOUCHED
#   * target database absent -> created and loaded
#   * an unattended restore keeps NOTHING of what it destroys, and the two flags
#     that used to control that are refused rather than ignored
#
#   * a dump that holds a psql command, or a function -> RESTORE_DUMP_REFUSED,
#     target UNTOUCHED; asked for at a shell, the function loads, the command never
#   * whatever the dump holds, it is loaded by a user with no rights on the
#     server, who is gone afterwards; the restored tables are the restorer's
#   * --check reads a dump and touches no database
#
# The "untouched" assertions are the point: verify-before-destroy means a bad
# key or corrupt archive can never leave a half-dropped database behind.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/sysadmin_tools"
ENGINE="$TOOLS/restore_database.sh"
BACKUP="$TOOLS/backup_database.sh"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

# This gate creates and drops roles (the RESTORE_ROLE_MISSING checks), which the
# site's own role may not, so it runs as postgres over the socket: root, or a
# developer's account the converger mapped, signs in by peer; a machine not
# switched over yet uses PGPASSWORD, ~/.pgpass, or a config still on postgres.
if [ -z "${PGPASSWORD:-}" ]; then
    CFG="$ROOT/config/Globalvars_site.php"
    READER="$ROOT/maintenance_scripts/install_tools/_config_value.php"
    if [ -f "$CFG" ] && [ "$(php "$READER" "$CFG" dbusername 2>/dev/null)" = "postgres" ]; then
        PGPASSWORD="$(php "$READER" "$CFG" dbpassword 2>/dev/null)"
        export PGPASSWORD
    fi
fi

if ! psql -U postgres -c "SELECT 1;" >/dev/null 2>&1; then
    # A machine with no PostgreSQL has nothing to test. One whose server answers
    # but refuses the sign-in has lost this gate's coverage: that is a failure.
    if pg_isready -q >/dev/null 2>&1; then
        echo "  FAIL: PostgreSQL is running but refuses postgres over the socket: $(psql -U postgres -c 'SELECT 1;' 2>&1 | head -1)"
        echo "RESULT: FAIL 0 1"
        exit 1
    fi
    echo "  SKIP: no PostgreSQL on this machine"
    echo "RESULT: PASS 0 0"
    exit 0
fi

# What a killed run of this gate left behind.
# shellcheck source=/dev/null
. "$ROOT/public_html/tests/lib/scratch_databases.sh"
PGUSER=postgres reclaim_scratch_databases jt_rt_src jt_rt_dst
PGUSER=postgres reclaim_scratch_roles "jt_rt_role_" "Jt Rt Role "

SUF=$$
SRC="jt_rt_src_$SUF"
DST="jt_rt_dst_$SUF"
WORK=$(mktemp -d)
KEYF="$WORK/key"; openssl rand -base64 32 > "$KEYF"
BADKEY="$WORK/badkey"; openssl rand -base64 32 > "$BADKEY"

ROLE_A="jt_rt_role_$SUF"
ROLE_B="Jt Rt Role $SUF"
cleanup() {
    dropdb -U postgres --if-exists "$SRC" >/dev/null 2>&1
    dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1
    psql -U postgres -q -c "DROP ROLE IF EXISTS \"$ROLE_A\"; DROP ROLE IF EXISTS \"$ROLE_B\";" >/dev/null 2>&1
    rm -rf "${WORK:?}"
}
trap cleanup EXIT

# --- Build a source database with known content -------------------------------
dropdb -U postgres --if-exists "$SRC" >/dev/null 2>&1
createdb -U postgres "$SRC"
psql -U postgres -d "$SRC" -q -c \
    "CREATE TABLE t(id int primary key, v text); INSERT INTO t SELECT g,'row'||g FROM generate_series(1,500) g;"
SRC_COUNT=$(psql -U postgres -d "$SRC" -XtAc "SELECT count(*) FROM t")
chk "source database seeded" "$SRC_COUNT" "500"

# --- Encrypted backup via the shipped backup script ---------------------------
( cd "$WORK" && BACKUP_ENCRYPTION_KEY="$(cat "$KEYF")" bash "$BACKUP" --non-interactive "$SRC" >/dev/null 2>&1 )
ENC=$(ls -t "$WORK/$SRC"-*.sql.gz.enc 2>/dev/null | head -1)
chk "encrypted archive produced" "$([ -n "$ENC" ] && [ -f "$ENC" ] && echo yes)" "yes"

# --- 1: correct-key encrypted restore into a fresh DB -------------------------
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
M=$(bash "$ENGINE" "$DST" "$ENC" --non-interactive --key-file "$KEYF" --db-user postgres 2>/dev/null)
chk "encrypted restore marker" "$M" "RESTORE_OK"
chk "encrypted restore row count" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "500"

# --- 2: wrong key -> DECRYPT_FAILED, target untouched -------------------------
psql -U postgres -d "$DST" -q -c "INSERT INTO t VALUES (99999,'sentinel');" >/dev/null 2>&1
M=$(bash "$ENGINE" "$DST" "$ENC" --non-interactive --key-file "$BADKEY" --db-user postgres 2>/dev/null)
chk "wrong-key marker is DECRYPT_FAILED" "$M" "DECRYPT_FAILED"
chk "wrong-key left the target untouched" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99999" 2>/dev/null)" "1"

# --- 3: truncated archive -> ARCHIVE_CORRUPT, target untouched ----------------
PLAIN="$WORK/plain.sql.gz"; pg_dump -U postgres "$SRC" | gzip > "$PLAIN"
head -c 200 "$PLAIN" > "$WORK/trunc.sql.gz"
M=$(bash "$ENGINE" "$DST" "$WORK/trunc.sql.gz" --non-interactive --db-user postgres 2>/dev/null)
chk "truncated marker is ARCHIVE_CORRUPT" "$M" "ARCHIVE_CORRUPT"
chk "truncated left the target untouched" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99999" 2>/dev/null)" "1"

# --- 4: plaintext .sql.gz roundtrip ------------------------------------------
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
M=$(bash "$ENGINE" "$DST" "$PLAIN" --non-interactive --db-user postgres 2>/dev/null)
chk "plaintext restore marker" "$M" "RESTORE_OK"
chk "plaintext restore row count" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "500"

# --- 5: plain .sql roundtrip ---------------------------------------------------
RAWSQL="$WORK/raw.sql"; pg_dump -U postgres "$SRC" > "$RAWSQL"
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
M=$(bash "$ENGINE" "$DST" "$RAWSQL" --non-interactive --db-user postgres 2>/dev/null)
chk "plain .sql restore marker" "$M" "RESTORE_OK"
chk "plain .sql restore row count" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "500"
chk "everybody may look names up in public, as in any database" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM pg_namespace, aclexplode(nspacl) WHERE nspname = 'public' AND grantee = 0 AND privilege_type = 'USAGE'" 2>/dev/null)" "1"
# At a terminal, of no size: psql would show every answer in a pager and wait.
SAID="$(timeout 60 script -qec "$(printf '%q ' bash "$ENGINE" "$DST" "$RAWSQL" --db-user postgres)" /dev/null </dev/null 2>/dev/null | tr -d '\r' | grep -c '^RESTORE_OK$')"
chk "at a terminal nothing waits for a key" "$SAID" "1"

# --- 6: non-SQL file named .sql -> shape check refuses PRE-destroy -------------
NOTSQL="$WORK/notsql.sql"
printf '<html><body>502 Bad Gateway</body></html>\n%s\n' "junk line" > "$NOTSQL"
psql -U postgres -d "$DST" -q -c "INSERT INTO t VALUES (99998,'sentinel2');" >/dev/null 2>&1
M=$(bash "$ENGINE" "$DST" "$NOTSQL" --non-interactive --db-user postgres 2>/dev/null)
chk "non-SQL .sql marker is ARCHIVE_CORRUPT" "$M" "ARCHIVE_CORRUPT"
chk "non-SQL .sql left the target untouched" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99998" 2>/dev/null)" "1"

# --- 7: mid-load failure AFTER the schema drop -> RESTORE_LOAD_FAILED ----------
# Valid SQL head (passes the shape check), then a statement that fails: the
# schema is dropped, the load starts, and ON_ERROR_STOP aborts partway. This is
# the only path allowed to modify the database and then fail — the marker and
# exit code must say so honestly.
MIDFAIL="$WORK/midfail.sql"
# What a dump opens and closes with; one without them is refused as damaged.
OPENS="-- PostgreSQL database dump"; CLOSES="-- PostgreSQL database dump complete"
{
    echo "$OPENS"
    echo "CREATE TABLE public.t(id int primary key, v text);"
    printf 'COPY public.t (id, v) FROM stdin;\n1\ta\n\\.\n'
    printf 'COPY public.no_such_table (id) FROM stdin;\n1\n\\.\n'
    echo "$CLOSES"
} > "$MIDFAIL"
M=$(bash "$ENGINE" "$DST" "$MIDFAIL" --non-interactive --db-user postgres 2>/dev/null)
RC=$?
chk "mid-load failure marker is RESTORE_LOAD_FAILED" "$M" "RESTORE_LOAD_FAILED"
chk "mid-load failure exit code is 6" "$RC" "6"
chk "mid-load failure did replace the schema (partial load visible)" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "1"

# --- 7b: dump from a newer PostgreSQL -> refused BEFORE the schema drop --------
# The version is written into the dump header, so this is knowable with nothing
# yet destroyed. 99 rather than a real number keeps the assertion true whatever
# major this box runs. Restoring an 18 dump into a 16 server is what found it:
# the load died on SET transaction_timeout at line 13, target already emptied.
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
psql -U postgres -d "$DST" -q -c "CREATE TABLE t(id int primary key, v text);" >/dev/null 2>&1
psql -U postgres -d "$DST" -q -c "INSERT INTO t VALUES (99997,'sentinel3');" >/dev/null 2>&1
TOONEW="$WORK/toonew.sql"
{
    echo "--"
    echo "-- PostgreSQL database dump"
    echo "--"
    echo ""
    echo "-- Dumped from database version 99.1"
    echo "-- Dumped by pg_dump version 99.1"
    echo ""
    echo "CREATE TABLE t(id int primary key, v text);"
} > "$TOONEW"
M=$(bash "$ENGINE" "$DST" "$TOONEW" --non-interactive --db-user postgres 2>/dev/null)
chk "newer-dump marker is RESTORE_SERVER_TOO_OLD" "${M%% *}" "RESTORE_SERVER_TOO_OLD"
chk "newer-dump left the target untouched" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99997" 2>/dev/null)" "1"

# --- 7c: roles the dump names that this server lacks -------------------------
# A dump carries GRANT ... TO a role but never the role. scrolldaddy's grants
# its DNS resolvers' reader role 143 times, so a restore onto a fresh server
# failed on the first GRANT, after the schema drop. The roles are made here on
# the source, granted, dumped, then dropped, so the target server lacks them.
psql -U postgres -q -c "CREATE ROLE \"$ROLE_A\" NOLOGIN; CREATE ROLE \"$ROLE_B\" NOLOGIN;" >/dev/null 2>&1
psql -U postgres -d "$SRC" -q -c "GRANT SELECT ON t TO \"$ROLE_A\", \"$ROLE_B\";" >/dev/null 2>&1
ROLESQL="$WORK/roles.sql"; pg_dump -U postgres "$SRC" > "$ROLESQL"
psql -U postgres -d "$SRC" -q -c "REVOKE SELECT ON t FROM \"$ROLE_A\", \"$ROLE_B\";" >/dev/null 2>&1
psql -U postgres -q -c "DROP ROLE \"$ROLE_A\"; DROP ROLE \"$ROLE_B\";" >/dev/null 2>&1
chk "the roles are absent before the restore" \
    "$(psql -U postgres -XtAc "SELECT count(*) FROM pg_roles WHERE rolname IN ('$ROLE_A', '$ROLE_B')")" "0"
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
M=$(bash "$ENGINE" "$DST" "$ROLESQL" --non-interactive --db-user postgres 2>"$WORK/roles.err")
chk "a dump naming absent roles restores" "$M" "RESTORE_OK"
chk "restored row count" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "500"
chk "both roles were created, neither may log in" \
    "$(psql -U postgres -XtAc "SELECT count(*) FROM pg_roles WHERE rolname IN ('$ROLE_A', '$ROLE_B') AND NOT rolcanlogin")" "2"
chk "the dump's grant reached the quoted role" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT has_table_privilege('$ROLE_B', 't', 'SELECT')")" "t"
chk "the log names each role created" \
    "$(grep -c "Created role '\($ROLE_A\|$ROLE_B\)' without login" "$WORK/roles.err")" "2"
M=$(bash "$ENGINE" "$DST" "$ROLESQL" --non-interactive --db-user postgres 2>"$WORK/roles2.err")
chk "a second restore finds the roles and creates none" \
    "$M/$(grep -c 'Created role' "$WORK/roles2.err")" "RESTORE_OK/0"

# A role this server cannot create (the pg_ prefix is reserved) is refused
# before the drop, with the target as it was.
psql -U postgres -d "$DST" -q -c "INSERT INTO t VALUES (99996,'sentinel4');" >/dev/null 2>&1
NOROLE="$WORK/norole.sql"
{
    echo "$OPENS"
    echo "-- Dumped by pg_dump version 16.0"
    echo "CREATE TABLE public.t(id int primary key, v text);"
    echo "GRANT SELECT ON TABLE public.t TO pg_jt_rt_reserved_$SUF;"
    echo "$CLOSES"
} > "$NOROLE"
M=$(bash "$ENGINE" "$DST" "$NOROLE" --non-interactive --db-user postgres 2>/dev/null)
RC=$?
chk "an uncreatable role is RESTORE_ROLE_MISSING, exit 9" "$M/$RC" "RESTORE_ROLE_MISSING/9"
chk "an uncreatable role left the target untouched" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99996" 2>/dev/null)" "1"
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1
psql -U postgres -q -c "DROP ROLE IF EXISTS \"$ROLE_A\"; DROP ROLE IF EXISTS \"$ROLE_B\";" >/dev/null 2>&1

# --- 7d: a dump can only put back data ----------------------------------------
load_users() { psql -U postgres -XtAc "SELECT count(*) FROM pg_roles WHERE rolname LIKE 'jy_restore_%'"; }
USERS_BEFORE="$(load_users)"
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
psql -U postgres -d "$DST" -q -c "CREATE TABLE t(id int primary key, v text); INSERT INTO t VALUES (99995,'sentinel5');" >/dev/null 2>&1
untouched() { psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE id=99995" 2>/dev/null; }
HOSTILE="$WORK/hostile.sql"
{ printf '\\restrict abc\n'; cat "$RAWSQL" | grep -v '^\\\(un\)\?restrict '; printf '\\unrestrict abc\n\\! touch %s/reached\n' "$WORK"; } > "$HOSTILE"
M=$(bash "$ENGINE" "$DST" "$HOSTILE" --non-interactive 2>"$WORK/hostile.err"); RC=$?
chk "a dump that closes its own guard and holds a psql command is refused, exit 12" "$M/$RC" "RESTORE_DUMP_REFUSED/12"
M=$(bash "$ENGINE" "$DST" "$HOSTILE" --allow-unlisted 2>/dev/null </dev/null)
chk "asked for at a shell too" "$M" "RESTORE_DUMP_REFUSED"
chk "the command never ran and the target is untouched" "$([ -e "$WORK/reached" ] && echo ran)/$(untouched)" "/1"
FUNCTION="$WORK/function.sql"
{
    echo "$OPENS"
    echo "CREATE TABLE public.t(id int primary key, v text);"
    printf 'CREATE FUNCTION public.ok(integer) RETURNS boolean\n    LANGUAGE sql\n    AS $_$ SELECT current_setting(%sis_superuser%s) = %soff%s; $_$;\n' "'" "'" "'" "'"
    printf 'ALTER TABLE ONLY public.t\n    ADD CONSTRAINT seen CHECK (public.ok(id));\n'
    printf 'COPY public.t (id, v) FROM stdin;\n1\ta\n\\.\n'
    echo "CREATE VIEW public.names AS SELECT v FROM public.t;"
    echo "$CLOSES"
} > "$FUNCTION"
M=$(bash "$ENGINE" "$DST" "$FUNCTION" --non-interactive 2>"$WORK/function.err"); RC=$?
chk "a dump with a function and a view is refused, each named, and how to load it said" \
    "$M/$RC/$(grep -c -- '- CREATE FUNCTION public.ok (line 3)\|- CREATE VIEW public.names (line \|--allow-unlisted' "$WORK/function.err")" "RESTORE_DUMP_REFUSED/12/3"
chk "and the target is untouched" "$(untouched)" "1"
M=$(bash "$ENGINE" "$DST" "$FUNCTION" --non-interactive --allow-unlisted 2>/dev/null)
chk "no job may ask for it" "$M/$(untouched)" "RESTORE_USAGE_ERROR/1"
M=$(bash "$ENGINE" "$DST" "$FUNCTION" --allow-unlisted 2>"$WORK/function2.err" </dev/null)
chk "a person at a shell may" "$M/$(psql -U postgres -d "$DST" -XtAc 'SELECT count(*) FROM names')" "RESTORE_OK/1"
chk "what the function ran as during the load was no superuser (the constraint it guards held)" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM pg_constraint WHERE conname = 'seen' AND convalidated")" "1"
chk "and all of it is the restorer's" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT string_agg(DISTINCT pg_get_userbyid(o), ',') FROM (SELECT relowner o FROM pg_class WHERE relnamespace = 'public'::regnamespace UNION SELECT proowner FROM pg_proc WHERE pronamespace = 'public'::regnamespace UNION SELECT nspowner FROM pg_namespace WHERE nspname = 'public') x")" "postgres"
WHO="$WORK/who.sql"
{
    echo "$OPENS"
    echo "CREATE TABLE public.who(n int, loader text DEFAULT CURRENT_USER, super text DEFAULT current_setting('is_superuser'::text));"
    printf 'COPY public.who (n) FROM stdin;\n1\n\\.\n'
    echo "$CLOSES"
} > "$WHO"
M=$(bash "$ENGINE" "$DST" "$WHO" --non-interactive 2>/dev/null)
chk "a dump is loaded by a user of its own, not a superuser" \
    "$M/$(psql -U postgres -d "$DST" -XtAc "SELECT (loader ~ '^jy_restore_[0-9a-f]{12}\$')::text || super FROM who")" "RESTORE_OK/trueoff"
chk "who is gone after every one of these" "$(load_users)" "$USERS_BEFORE"
# What the database's owner set for its sessions does not reach the restore's own.
psql -U postgres -q -c "ALTER DATABASE \"$DST\" SET standard_conforming_strings = off; ALTER DATABASE \"$DST\" SET search_path = 'nowhere';" >/dev/null 2>&1
M=$(bash "$ENGINE" "$DST" "$RAWSQL" --non-interactive 2>/dev/null)
chk "settings left on the database do not change how it is read" "$M/$(psql -U postgres -d "$DST" -XtAc 'SELECT count(*) FROM public.t')" "RESTORE_OK/500"
HALF="$WORK/half.sql"; sed '/^-- PostgreSQL database dump complete$/,$d' "$RAWSQL" > "$HALF"
M=$(bash "$ENGINE" "$DST" "$HALF" --non-interactive 2>"$WORK/half.err"); RC=$?
chk "a dump that stopped between two tables is refused, and the database is as it was" \
    "$M/$RC/$(grep -c 'stops before the line' "$WORK/half.err")/$(psql -U postgres -d "$DST" -XtAc 'SELECT count(*) FROM public.t')" "ARCHIVE_CORRUPT/5/1/500"
M=$(bash "$ENGINE" --check "$RAWSQL" --non-interactive 2>/dev/null); RC=$?
chk "--check passes a good dump" "$M/$RC" "RESTORE_CHECK_OK/0"
M=$(bash "$ENGINE" --check "$ENC" --non-interactive --key-file "$KEYF" 2>/dev/null); RC=$?
chk "an encrypted one too" "$M/$RC" "RESTORE_CHECK_OK/0"
M=$(bash "$ENGINE" --check "$FUNCTION" --non-interactive 2>/dev/null); RC=$?
chk "and refuses what a restore would" "$M/$RC" "RESTORE_DUMP_REFUSED/12"

# --- 8: target database absent -> created and loaded ---------------------------
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1
M=$(bash "$ENGINE" "$DST" "$PLAIN" --non-interactive --db-user postgres 2>/dev/null)
chk "absent-target restore marker (createdb branch)" "$M" "RESTORE_OK"
chk "absent-target restore row count" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t" 2>/dev/null)" "500"

# --- 9: nothing is saved before the schema is dropped -------------------------
#
# The inverse of what this section used to assert, and the change is a decision
# rather than a regression (owner, 2026-08-30). A restore happens because the
# current state is wrong, so dumping it first preserved the thing being
# discarded and left a full copy of the database, per restore, for ever.
#
# It is checked rather than merely removed because "no file appears" is exactly
# the kind of property that comes back by accident — a caller re-adding a flag,
# a merge restoring a stage. And the flags are checked as REFUSALS: the script
# rejects unknown options, so a caller still passing one gets a failed restore
# rather than a silently ignored argument, and that is worth knowing here rather
# than on a node.
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
psql -U postgres -d "$DST" -q -c "CREATE TABLE t(id int, v text); INSERT INTO t VALUES (1,'about-to-be-destroyed');" >/dev/null 2>&1
rm -f "$WORK"/*-pre-restore.sql.gz*
M=$(bash "$ENGINE" "$DST" "$PLAIN" --non-interactive --db-user postgres 2>/dev/null)
chk "unattended restore still succeeds" "$M" "RESTORE_OK"
chk "an unattended restore leaves no dump of what it destroyed" \
    "$(ls "$WORK"/*-pre-restore.sql.gz* 2>/dev/null | wc -l)" "0"
# Nowhere else either: a dump written to the caller's working directory would be
# the same copy in a worse place.
chk "and none in the working directory" \
    "$(ls ./*-pre-restore.sql.gz* 2>/dev/null | wc -l)" "0"
# The destroyed row is genuinely gone — proving the restore really did replace
# the schema, so the absence above is "nothing was kept" and not "nothing ran".
chk "the state it replaced is gone" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT count(*) FROM t WHERE v='about-to-be-destroyed'" 2>/dev/null)" "0"

# The two flags are gone, and the script refuses them rather than ignoring them.
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
bash "$ENGINE" "$DST" "$PLAIN" --non-interactive --no-pre-restore-dump --db-user postgres >/dev/null 2>&1
chk "--no-pre-restore-dump is refused, not ignored" "$?" "1"
bash "$ENGINE" "$DST" "$PLAIN" --non-interactive --pre-restore-dump-dir "$WORK" --db-user postgres >/dev/null 2>&1
chk "--pre-restore-dump-dir is refused, not ignored" "$?" "1"

# No caller may still be passing them. A refused flag is a failed restore, and
# the callers that used to pass these are the dashboard's own restore paths.
# Invocations only. A test that ASSERTS the flags are gone names them too, and
# so does restore_database.sh's own changelog; neither passes one to anything.
CALLERS=$(grep -rn -- "--no-pre-restore-dump\|--pre-restore-dump-dir" \
    "$ROOT/maintenance_scripts" "$ROOT/public_html/plugins" 2>/dev/null \
    | grep -v "/tests/" | grep -v "restore_database.sh:" | grep -v "^\s*#" | wc -l)
chk "no caller still passes a removed flag" "$CALLERS" "0"

# --- The recovery key a site holds proven survives a restore (B41) -------------
# A dump from before a key rotation names the key rotated away from. Loaded as it
# is, the site would seal its next backups to it, and its management node would
# re-seal every machine's break-glass copy to it.
KEY_OLD="$(head -c 32 /dev/urandom | base64)"; FPR_OLD="$(printf '%s' "$KEY_OLD" | base64 -d | sha256sum | awk '{ print $1 }')"
KEY_NEW="$(head -c 32 /dev/urandom | base64)"; FPR_NEW="$(printf '%s' "$KEY_NEW" | base64 -d | sha256sum | awk '{ print $1 }')"
settings_db() {  # DB KEY PROOF
    dropdb -U postgres --if-exists "$1" >/dev/null 2>&1; createdb -U postgres "$1"
    psql -U postgres -d "$1" -q -v k="$2" -v p="$3" >/dev/null 2>&1 <<'SQL'
CREATE TABLE stg_settings (stg_setting_id bigserial PRIMARY KEY, stg_name varchar(100) UNIQUE, stg_value text,
    stg_usr_user_id int, stg_create_time timestamp DEFAULT now(), stg_update_time timestamp DEFAULT now(), stg_group_name varchar(255));
INSERT INTO stg_settings (stg_name, stg_value, stg_group_name) VALUES
    ('backup_recovery_public_key', :'k', 'backups'), ('backup_recovery_public_key_proven_fpr', :'p', 'backups'), ('site_name', 'before', 'general');
SQL
}
key_now() { psql -U postgres -d "$1" -XtA -F'|' -c "SELECT (SELECT stg_value FROM stg_settings WHERE stg_name = 'backup_recovery_public_key'), (SELECT stg_value FROM stg_settings WHERE stg_name = 'backup_recovery_public_key_proven_fpr')" 2>/dev/null; }
settings_db "$SRC" "$KEY_OLD" "$FPR_OLD"
OLDDUMP="$WORK/old_key.sql"; pg_dump -U postgres "$SRC" > "$OLDDUMP"
settings_db "$DST" "$KEY_NEW" "$FPR_NEW"
psql -U postgres -d "$DST" -q -c "UPDATE stg_settings SET stg_value = 'after' WHERE stg_name = 'site_name'" >/dev/null 2>&1
OUT=$(bash "$ENGINE" "$DST" "$OLDDUMP" --non-interactive --db-user postgres 2>&1 >/dev/null)
chk "a restore from before a rotation keeps the site's proven key and its proof, and says so" \
    "$(key_now "$DST")|$(grep -c "Kept this site's recovery key ${FPR_NEW:0:16}. The backup names ${FPR_OLD:0:16}" <<< "$OUT")" "$KEY_NEW|$FPR_NEW|1"
chk "and everything else is the backup's" \
    "$(psql -U postgres -d "$DST" -XtAc "SELECT stg_value FROM stg_settings WHERE stg_name = 'site_name'")" "before"
settings_db "$DST" "$KEY_NEW" ""
bash "$ENGINE" "$DST" "$OLDDUMP" --non-interactive --db-user postgres >/dev/null 2>&1
chk "a key not yet proven gives way to the backup's" "$(key_now "$DST")" "$KEY_OLD|$FPR_OLD"
dropdb -U postgres --if-exists "$DST" >/dev/null 2>&1; createdb -U postgres "$DST"
bash "$ENGINE" "$DST" "$OLDDUMP" --non-interactive --db-user postgres >/dev/null 2>&1
chk "a database with no key of its own takes the backup's" "$(key_now "$DST")" "$KEY_OLD|$FPR_OLD"
psql -U postgres -d "$SRC" -q -c "DELETE FROM stg_settings WHERE stg_name LIKE 'backup_recovery%'" >/dev/null 2>&1
pg_dump -U postgres "$SRC" > "$WORK/no_key.sql"
settings_db "$DST" "$KEY_NEW" "$FPR_NEW"
bash "$ENGINE" "$DST" "$WORK/no_key.sql" --non-interactive --db-user postgres >/dev/null 2>&1
chk "a backup from before any key: the site's proven key is written in" "$(key_now "$DST")" "$KEY_NEW|$FPR_NEW"

echo
if [ "$failed" -eq 0 ]; then
    echo "RESULT: PASS $passed $failed"
    exit 0
fi
echo "RESULT: FAIL $passed $failed"
exit 1
