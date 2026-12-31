#!/usr/bin/env bash
#Version 3.29 - No id is handed out twice: the id counters of the database being replaced are read before it is
#                dropped, and one the backup holds further back is moved on to where it had come (card 440); a
#                load that fails leaves them, and the proven recovery key, noted on the database for the next
#                try, which forgot that key (card 447). The counter of Drive's change log is the backup's: a
#                device that syncs is told to look at everything when it has read further than that
#Version 3.28 - A backup can only put back data. The dump is read whole before anything is dropped (_dump_check.php):
#                tables, rows, sequences, indexes, comments and grants on them, and any other statement is refused by
#                name (RESTORE_DUMP_REFUSED, exit 12; --allow-unlisted lets a person at a shell load it anyway). It
#                loads as a user made for this one restore, who owns the database being filled and nothing else, with
#                every psql command shut (\restrict); so do the steps after the load. As postgres are left only the
#                steps that touch no object of the site's: roles, rename, the empty schema, the hand-over.
#                --check reads the dump and touches no database
#Version 3.27 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no;
#                a warning psql prints before its answer is not taken for the answer
#Version 3.26 - The site script it starts is not handed the pipe a restore keeps the data root growing with (8>&-)
#Version 3.25 - One schema is dropped at a time on a server: many restores at once filled PostgreSQL's room for
#              locks and all failed. The wait comes before the database is closed
#Version 3.24 - An option with no value after it is refused (the script looped on it forever), and an unknown
#   option prints RESTORE_USAGE_ERROR like every other usage error
#Version 3.23 - The key canary check finds the site by its database name (site_config_of_database), as the
#   hand-over to the site's role does: it waited for a CONFIG_FILE no caller sets, so it never warned
#Version 3.22 - Every psql this script runs reports errors tersely (VERBOSITY=terse): the message, with no
#   DETAIL and no CONTEXT line. A failed load used to print the row it stopped on
#   (CONTEXT: COPY table, line N: the whole row), and this script's output leaves the machine in a job's result
#Version 3.21 - The key canary check loads the site, so it is started with descriptor 9 closed: a restore's host
#   runner lock is never handed to a process that goes on as the web server's user
#   (specs/root_loads_no_plugin_class.md WP9)
#Version 3.20 - The rename that closes the database pauses for ended sessions only when it ended one (it
#               paused half a second on every rename, two a restore)
#Version 3.19 - The envelope beside an archive is opened with --archive: one whose key says it carries a tamper
#              tag opens only when the archive is the one the tag names, and a mismatch stops the restore instead
#              of falling through to a standing key
#Version 3.18 - As postgres, root signs in by peer (_pg_admin.sh, specs/postgres_superuser_peer_auth.md); the .pgpass,
#              db_admin.php and config-password lookups go. A restored site still on postgres, or on a role this
#              server lacks, is given its role in the same run (site_db_role.sh) when the restore runs as root
#Version 3.17 - The dump's OWNER TO statements come out before the load (stage 1b, _dump_without_owners.sh), so the
#              site's own non-superuser role can restore; after the load the site's role is given the database
#              and everything in it (_db_ownership_sql.sh): the site is the one whose config names this database,
#              a missing role or a failed hand-over is RESTORE_OWNER_FAILED (exit 11), a restore as a joinery_*
#              role needs nothing; the postgres password is read from the root-only config/db_admin.php before a
#              config still on postgres (mail_access_hardening WP4, Q4; reviewer2 B4)
#Version 3.16 - The database is renamed out of the way for the load and back once it is whole (or as it is, if
#              the load fails): a page or scheduled task writing mid-load collided with the dump's own rows,
#              and the load stopped with the schema already dropped (B24)
#Version 3.15 - After the load, the backup runs the dump holds as running are settled: none is running on this
#              machine. The run a chain restore names (--restored-run) is recorded as finished, since its
#              archive is what was loaded; any other is marked never finished. A restored site listed the
#              backup that made it as in progress for ever (B19)
#Version 3.14 - After the load, the key canary says whether the database's sealed values open with this
#               site's secret_box_key; a dump from a site with another key is said loudly
#               (RESTORE_SECRET_KEY_MISMATCH), with the remedy, since every secret setting is sealed
#Version 3.13 - The recovery key the database holds proven is put back after the load: a dump from before a
#              key rotation names the key rotated away from, and loaded as it is the site would seal its next
#              backups to it and its management node would re-seal every machine's break-glass copy to it
#Version 3.12 - A loaded dump is analyzed before RESTORE_OK: a dump carries no planner statistics
#Version 3.11 - Comment only: the stage holds the gz and the dump together while gunzip runs
#Version 3.10 - The dump stages beside the archive, not in /tmp. On Ubuntu 26.04 /tmp is a tmpfs
#              sized from RAM, and a plain dump larger than it could not be restored at all
#              (restore_project.sh 1.4.1 moved its extraction for the same reason). The
#              decrypted .gz is removed once the plain dump is written, so the stage never holds
#              both. The unsealed archive key stays in /tmp: it is small, and RAM is where it
#              belongs
#Version 3.9 - Comments only: the role a dump names is illustrated by the mailbox plugin's
#              iemap_* role. scrolldaddy_reader, the earlier example, is gone
#              (specs/dns_resolvers_read_over_https.md WP7)
#Version 3.8 - Every role the dump names exists before the schema is dropped. A missing one is
#              created without login; one that cannot be created is refused as
#              RESTORE_ROLE_MISSING with the database untouched. A dump that grants to a role the
#              target lacks (scrolldaddy_reader) used to fail its load after the drop
#Version 3.7 - The pre-restore safety dump is GONE, with its two flags. A restore happens
#              because the current state is wrong; dumping it first preserved the thing being
#              discarded and kept a full copy of the database per restore, for ever. Owner
#              decision 2026-08-30. See stage 2 for what is given up
#Version 3.5 - The pre-restore safety dump is taken in --non-interactive mode too. It used to be
#              skipped there on the grounds that "the dashboard always prepends its own
#              auto-backup step" — true of the SSH path and structurally impossible on the
#              primitive path, where one job runs one script. Every unattended restore over the
#              agent channel therefore dropped a live schema with no dump behind it. The caller
#              that really has taken one passes --no-pre-restore-dump
#Version 3.4 - An envelope-sealed archive restores unattended: when no --key-file is given, the
#              <archive>.keys.json sidecar beside it is opened with this machine's own
#              backup_site_key, the way restore_project.sh 1.3.0 already does
#Version 3.3 - A dump from a newer PostgreSQL is refused before the schema is dropped, not
#              after the load fails on it. An 18 dump into a 16 server died on line 13 with
#              the target already emptied
#Version 3.2 - Stale-staging sweep at startup (SIGKILL strands run no trap); jy_restore_ temp prefix
#Version 3.1 - Staging writes checked (a truncated staged file can never load); plain-SQL sanity
#              check before destroy; key via stdin (never argv); DB probe failures distinguished
#              (DB_UNREACHABLE) from load failures; every exit path emits a marker
#Version 3.0 - Single restore engine: verify-before-destroy, schema-replace, machine-readable markers

# The one implementation of PostgreSQL restore used by every path (dashboard
# jobs, project restore, from-backup install, manual ops). Contract:
#
#   restore_database.sh DB_NAME FILE [--non-interactive] [--key-file PATH]
#                       [--db-user USER] [--allow-unlisted]
#   restore_database.sh --check FILE [--key-file PATH]
#
#   * A BACKUP CAN ONLY PUT BACK DATA. Three things hold, each without the
#     others. The dump is read whole before the database is touched, and one
#     that holds anything but tables, their rows, sequences, indexes, comments
#     and grants on them is refused by name (_dump_check.php). It is loaded by a
#     database user made for this restore and dropped after it, who owns the
#     database being filled and may do nothing else on the server, not by
#     postgres. And psql runs no command the file holds (\restrict with a key of
#     this run's own).
#   * --allow-unlisted: a person at a shell may load a backup the reader refuses
#     for what it holds, still as that user and with psql's commands shut. Not
#     with --non-interactive, so no job can ask for it. A file that cannot be
#     read safely is refused either way.
#   * --check stops after the read, with RESTORE_CHECK_OK or the refusal:
#     restore_chain.sh asks before it replaces any file.
#   * NOTHING IS SAVED BEFORE THE SCHEMA IS DROPPED. A restore happens because
#     the current state is wrong, so a safety dump preserved the very thing
#     being discarded, and kept a full copy of the database per restore for
#     ever. Removed deliberately (owner, 2026-08-30) -- see stage 2.
#   * Verify before destroy: the archive is decrypted (if .enc) and integrity-
#     checked into a temp file BEFORE the target database is touched. A bad key,
#     truncated file, or corrupt archive exits with the database untouched.
#   * Replace semantics: DROP SCHEMA public CASCADE; CREATE SCHEMA public; then
#     load under ON_ERROR_STOP=1.
#   * One schema is dropped at a time on a server: the drop locks every object
#     of the database at once, and all databases share one room for locks.
#   * Closed while it is replaced: the database is renamed DB_NAME__restoring for
#     the load, so nothing that asks for it by name writes to it mid-load, and is
#     renamed back once loaded, or as it is if the load fails (stage 3).
#   * All informational output goes to stderr. stdout carries ONLY one terminal
#     marker so callers (JobResultProcessor) can parse the outcome:
#         RESTORE_OK | BACKUP_KEY_MISSING | DECRYPT_FAILED
#         ARCHIVE_CORRUPT | RESTORE_LOAD_FAILED | DB_UNREACHABLE
#         RESTORE_USAGE_ERROR | RESTORE_SERVER_TOO_OLD | RESTORE_ROLE_MISSING
#         RESTORE_DB_BUSY | RESTORE_OWNER_FAILED | RESTORE_DUMP_REFUSED
#     Two markers leave the database modified: RESTORE_LOAD_FAILED (the load
#     stopped part way) and RESTORE_OWNER_FAILED (exit 11: the data is whole
#     and back under its name, but owned by a role the site does not connect
#     as, so the site cannot read it until site_db_role.sh runs). Every other
#     failure exits with it untouched.
#   * Roles: a role the dump names and the server lacks is created without
#     login before anything is dropped (stage 1c).
#   * The recovery key survives: a key the target holds proven (the
#     backup_recovery_public_key setting and its proof) is written back over
#     whatever the dump holds. It changes only by its rotation ceremony.
#   * Key resolution order: --key-file -> the envelope sidecar beside the
#     archive (opened with this machine's own config/backup_site_key) ->
#     $BACKUP_ENCRYPTION_KEY -> ~/.joinery_backup_key -> interactive prompt
#     (only when not --non-interactive).

set -o pipefail

# --- Everything informational goes to stderr; stdout is reserved for markers ---
info() { echo "$@" >&2; }

# Every psql below goes through this. A terse error is the message alone:
# PostgreSQL's DETAIL (a key's value) and CONTEXT (the row a COPY stopped on)
# are member data, and this script's output is sent to the management node.
# No psqlrc is read (-X), and what the owner of the database being replaced
# may have set for sessions in it (a search path of their own, a role to become,
# another way of reading quotes) does not reach a session of this script's:
# every name below is written with its schema. At a terminal psql would show a long
# answer in a pager and wait there for a key: it never does here.
PG_PINS='-c search_path=pg_catalog -c role=none -c standard_conforming_strings=on -c client_encoding=UTF8'
psql() { PGOPTIONS="$PG_PINS" command psql -X -P pager=off -v VERBOSITY=terse "$@"; }

# --- Parse arguments -----------------------------------------------------------
NON_INTERACTIVE=false
ALLOW_UNLISTED=false
CHECK_ONLY=false
KEY_FILE=""
DB_USER="postgres"
# The safety dump is ON by default, including unattended. A caller that has
# genuinely taken its own opts out; a caller that forgets gets the safe thing.
# That direction is the whole point of the flag — the previous shape assumed
# every unattended caller had prepended a dump, and the one that could not
# (a primitive runs one script) silently lost it.
# Where the safety dump goes. Empty means "beside the archive", which is right
# whenever the archive is sitting in a backup directory. A caller whose archive
# is in a staging directory it is about to delete has to say so — restore_project
# extracts beside the archive and cleans up after itself, so a dump written
# there would be removed by the very restore it exists to undo.
POSITIONAL=()

# An option that takes a value, and has none after it.
need_value() {  # OPTION ARGUMENTS-LEFT
    [ "$2" -ge 2 ] && return 0
    info "✗ Error: $1 needs a value"
    echo "RESTORE_USAGE_ERROR"
    exit 1
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --non-interactive|-n) NON_INTERACTIVE=true; shift ;;
        --allow-unlisted)     ALLOW_UNLISTED=true; shift ;;
        --check)              CHECK_ONLY=true; shift ;;
        --key-file)           need_value "$1" $#; KEY_FILE="$2"; shift 2 ;;
        --key-file=*)         KEY_FILE="${1#*=}"; shift ;;
        --db-user)            need_value "$1" $#; DB_USER="$2"; shift 2 ;;
        --db-user=*)          DB_USER="${1#*=}"; shift ;;
        --restored-run)       need_value "$1" $#; RESTORED_RUN="$2"; shift 2 ;;
        --help|-h)
            info "Usage: $0 DB_NAME FILE [--non-interactive] [--key-file PATH] [--db-user USER] [--restored-run CHAIN:SEQ:LEVEL:BYTES:UNIXTIME] [--allow-unlisted]"
            info "       $0 --check FILE [--key-file PATH]"
            info ""
            info "--allow-unlisted loads a dump that holds more than a backup does (a function, a trigger, a view), as a user with no other rights."
            info "Supported formats: .sql  .sql.gz  .sql.gz.enc"
            info "Markers (stdout): RESTORE_OK BACKUP_KEY_MISSING DECRYPT_FAILED ARCHIVE_CORRUPT RESTORE_LOAD_FAILED DB_UNREACHABLE RESTORE_USAGE_ERROR RESTORE_SERVER_TOO_OLD RESTORE_ROLE_MISSING RESTORE_DB_BUSY RESTORE_OWNER_FAILED RESTORE_DUMP_REFUSED RESTORE_CHECK_OK"
            exit 0
            ;;
        -*) info "✗ Unknown option: $1"; echo "RESTORE_USAGE_ERROR"; exit 1 ;;
        *)  POSITIONAL+=("$1"); shift ;;
    esac
done
set -- "${POSITIONAL[@]}"

if [ "$CHECK_ONLY" = true ]; then
    DB_NAME="(none: the dump is only read)"
    INPUT_FILE="$1"
else
    DB_NAME="$1"
    INPUT_FILE="$2"
fi
if [ "$ALLOW_UNLISTED" = true ] && [ "$NON_INTERACTIVE" = true ]; then
    info "✗ Error: --allow-unlisted is for a person at a shell, not for a job (--non-interactive)."
    echo "RESTORE_USAGE_ERROR"
    exit 1
fi

if [ -z "$DB_NAME" ] || [ -z "$INPUT_FILE" ]; then
    info "✗ Error: Missing required arguments."
    info "Usage: $0 DB_NAME FILE [--non-interactive] [--key-file PATH] [--db-user USER]"
    echo "RESTORE_USAGE_ERROR"
    exit 1
fi

if [ ! -f "$INPUT_FILE" ]; then
    info "✗ Error: File '$INPUT_FILE' does not exist."
    echo "RESTORE_USAGE_ERROR"
    exit 1
fi

# --- Temp-file bookkeeping / cleanup ------------------------------------------
# Staging uses a recognizable jy_restore_ prefix so stranded files are
# identifiable. The EXIT trap covers every normal exit, but a hard kill
# (SIGKILL — the agent's step timeout) runs no trap and can strand a decrypted
# plaintext dump. Self-healing: every run deletes its own stale leftovers, in
# /tmp (the key, and older runs' dumps) and beside the archive (the stage), so
# an orphan survives at most until the next backup/restore touches the box.
find /tmp -maxdepth 1 -type f -name 'jy_restore_*' -user "$(id -un)" -mmin +1440 -delete 2>/dev/null
find /tmp "$(dirname "$INPUT_FILE")" -maxdepth 1 -type d -name '*jy_restore_????????' -user "$(id -un)" \
    -mmin +1440 -exec rm -rf {} + 2>/dev/null
STAGE_DIR=""
GZ_TMP=""
SQL_TMP=""
KEY_TMP=""
cleanup() {
    # The user this restore made goes, and a database renamed out of the way for
    # its load goes back under its own name, however this run ends (stage 3).
    end_load_role
    put_back_database
    [ -n "$GZ_TMP" ]  && rm -f "$GZ_TMP"
    [ -n "$SQL_TMP" ] && rm -f "$SQL_TMP"
    [ -n "$STAGE_DIR" ] && rm -rf "${STAGE_DIR:?}"
    # An unsealed archive key must not outlive the restore that needed it.
    [ -n "$KEY_TMP" ] && rm -f "$KEY_TMP"
}
LOAD_DB=""; WORK_DB=""; LOAD_ROLE=""
put_back_database() { :; }
end_load_role() { :; }
trap cleanup EXIT

# --- Database authentication ----------------------------------------------------
# As postgres (the default): root signs in by peer, or on a machine not switched
# over yet with the password it had (_pg_admin.sh). As a site's own role
# (--db-user joinery_*, the backup verifier), the caller hands its password in
# PGPASSWORD. An engine run from a copy of sysadmin_tools alone has no helper
# beside it and signs in as psql does.
PG_ADMIN_HELPER="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../install_tools/_pg_admin.sh"
if [ "$CHECK_ONLY" = false ] && [ "$DB_USER" = "postgres" ] && [ -f "$PG_ADMIN_HELPER" ]; then
    # shellcheck source=../install_tools/_pg_admin.sh
    . "$PG_ADMIN_HELPER"
    if pg_admin_auth; then
        info "✓ Signed in to PostgreSQL as postgres (${PG_ADMIN_AUTH})."
    elif [ "$NON_INTERACTIVE" = true ]; then
        info "✗ Error: cannot sign in to PostgreSQL as postgres (run as root: it signs in by peer)."
        echo "DB_UNREACHABLE"
        exit 7
    fi
fi

# --- Encryption key resolution -------------------------------------------------
ENCRYPTION_KEY=""

# The key sealed to THIS machine, in the envelope beside THIS archive.
#
# A backup encrypted under an envelope key is not openable with the legacy
# standing key, and the plane used to bridge that gap itself: it opened
# <archive>.keys.json with the node's backup_site_key and passed the result as
# --key-file. A node restoring on its own behalf has no such helper, so without
# this an envelope-sealed archive is restorable over SSH and not otherwise —
# and the archives that matter most are envelope-sealed.
#
# ONLY REACHED WHEN NO --key-file WAS GIVEN. An explicit key is the caller
# saying which key to use, and this must not second-guess it; every existing
# caller passes one, so for them this function does not exist. It is tried
# ahead of the standing keys below because it is the key that provably belongs
# to this archive, while $BACKUP_ENCRYPTION_KEY and ~/.joinery_backup_key are
# defaults that happen to be present — and those return success on existence
# alone, so a later attempt would never be reached.
#
# Failure to open is not an error here: it means this archive was sealed to a
# different machine, and the standing keys are still worth trying.
resolve_key_from_envelope() {
    local sidecar="${INPUT_FILE}.keys.json"
    [ -f "$sidecar" ] || return 1

    local tools_dir; tools_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    local envelope_tool="${tools_dir}/backup_envelope.php"
    # {site root}/maintenance_scripts/sysadmin_tools -> {site root}/config.
    local site_key; site_key="$(dirname "$(dirname "$tools_dir")")/config/backup_site_key"

    [ -f "$envelope_tool" ] || return 1
    [ -f "$site_key" ] || return 1
    command -v php >/dev/null 2>&1 || return 1

    KEY_TMP=$(mktemp --suffix=.key /tmp/jy_restore_XXXXXXXX)
    # --archive: an envelope whose key says it carries a tamper tag is opened
    # only once the archive matches the size and hash the tag names.
    local open_rc=0 open_err=""
    open_err=$(php "$envelope_tool" open --sidecar "$sidecar" --private "$site_key" \
            --archive "$INPUT_FILE" --key-out "$KEY_TMP" 2>&1 >/dev/null) || open_rc=$?
    if [ "$open_rc" -eq 3 ]; then
        # The key opened and the archive is not the one it was sealed for. The
        # standing keys are not tried: none of them would make it so.
        rm -f "$KEY_TMP"; KEY_TMP=""
        info "✗ This archive does not match its tamper tag; nothing is restored. Database untouched."
        info "  $open_err"
        echo "ARCHIVE_CORRUPT"
        exit 5
    fi
    if [ "$open_rc" -ne 0 ]; then
        info "⚠️  The envelope beside this archive did not open with this machine's key."
        rm -f "$KEY_TMP"; KEY_TMP=""
        return 1
    fi

    ENCRYPTION_KEY=$(head -1 "$KEY_TMP" | tr -d '\n\r')
    rm -f "$KEY_TMP"; KEY_TMP=""
    if [ -n "$ENCRYPTION_KEY" ]; then
        info "✓ Archive key recovered from $(basename "$sidecar") using this machine's key."
        return 0
    fi
    return 1
}

resolve_key() {
    if [ -n "$KEY_FILE" ]; then
        [ -f "$KEY_FILE" ] || return 1
        ENCRYPTION_KEY=$(head -1 "$KEY_FILE" | tr -d '\n\r')
        [ -n "$ENCRYPTION_KEY" ] && return 0
        return 1
    fi
    if resolve_key_from_envelope; then
        return 0
    fi
    if [ -n "$BACKUP_ENCRYPTION_KEY" ]; then
        ENCRYPTION_KEY="$BACKUP_ENCRYPTION_KEY"
        return 0
    fi
    local kf="$HOME/.joinery_backup_key"
    if [ -f "$kf" ]; then
        ENCRYPTION_KEY=$(head -1 "$kf" | tr -d '\n\r')
        [ -n "$ENCRYPTION_KEY" ] && return 0
    fi
    if [ "$NON_INTERACTIVE" != true ]; then
        read -rsp "Decryption key: " ENCRYPTION_KEY < /dev/tty 2>/dev/null
        info ""
        [ -n "$ENCRYPTION_KEY" ] && return 0
    fi
    return 1
}

info "========================================="
info "POSTGRESQL DATABASE RESTORE"
info "Database:  $DB_NAME (user: $DB_USER)"
info "Source:    $INPUT_FILE"
info "========================================="

# --- Stage 1: produce a verified plaintext SQL temp file, DB UNTOUCHED ---------
# Beside the archive, on the disk that already holds it: on Ubuntu 26.04 /tmp is
# a tmpfs sized from RAM, and a 2.8 GB database's plain dump does not fit in a
# 2 GB machine's. /tmp only when the archive's directory is not writable here,
# and then said.
STAGE_DIR=$(mktemp -d "$(dirname "$INPUT_FILE")/.jy_restore_XXXXXXXX" 2>/dev/null) || STAGE_DIR=""
if [ -z "$STAGE_DIR" ]; then
    info "⚠️  Cannot stage beside the archive ($(dirname "$INPUT_FILE") is not writable); staging in /tmp."
    info "    On a box where /tmp is a tmpfs, a dump larger than it will not fit."
    STAGE_DIR=$(mktemp -d /tmp/jy_restore_XXXXXXXX)
fi
SQL_TMP="$STAGE_DIR/restore.sql"

stage_failed() {
    info "✗ Could not stage the restore file (disk full or I/O error?). Database untouched."
    echo "ARCHIVE_CORRUPT"
    exit 5
}

case "$INPUT_FILE" in
    *.enc)
        info "🔍 Encrypted archive — resolving key and decrypting."
        if ! resolve_key; then
            info "✗ No decryption key available (--key-file / the envelope sidecar beside the archive / \$BACKUP_ENCRYPTION_KEY / ~/.joinery_backup_key)."
            echo "BACKUP_KEY_MISSING"
            exit 3
        fi
        GZ_TMP="$STAGE_DIR/restore.sql.gz"
        # Key crosses on stdin, never argv (visible in ps for the whole decrypt).
        if ! printf '%s\n' "$ENCRYPTION_KEY" | openssl enc -aes-256-cbc -d -pbkdf2 -pass stdin -in "$INPUT_FILE" -out "$GZ_TMP" 2>/dev/null; then
            info "✗ Decryption failed (wrong key or corrupt archive). Database untouched."
            echo "DECRYPT_FAILED"
            exit 4
        fi
        if ! gunzip -t "$GZ_TMP" 2>/dev/null; then
            info "✗ Decrypted stream is not a valid gzip — almost certainly the wrong key. Database untouched."
            echo "DECRYPT_FAILED"
            exit 4
        fi
        # Checked: gunzip -t validated the ARCHIVE, but this write produces the
        # file that actually loads — a disk-full/I/O failure here would otherwise
        # stage a silently truncated dump that passes the non-empty check.
        gunzip -c "$GZ_TMP" > "$SQL_TMP" || stage_failed
        # Both are on disk only while gunzip runs (at its peak the stage holds
        # the gz and the growing dump, beside the archive); from here only the
        # plain dump, which is what loads. A disk that fills meanwhile fails
        # the gunzip above and nothing is loaded.
        rm -f "$GZ_TMP"; GZ_TMP=""
        ;;
    *.sql.gz)
        info "🔍 Compressed archive — verifying integrity."
        if ! gunzip -t "$INPUT_FILE" 2>/dev/null; then
            info "✗ Archive failed gzip integrity check (truncated or corrupt). Database untouched."
            echo "ARCHIVE_CORRUPT"
            exit 5
        fi
        gunzip -c "$INPUT_FILE" > "$SQL_TMP" || stage_failed
        ;;
    *.sql)
        info "🔍 Plain SQL file."
        cp "$INPUT_FILE" "$SQL_TMP" || stage_failed
        ;;
    *)
        info "⚠️  Unknown extension — treating as plain SQL."
        cp "$INPUT_FILE" "$SQL_TMP" || stage_failed
        ;;
esac

if [ ! -s "$SQL_TMP" ]; then
    info "✗ Prepared restore file is empty. Database untouched."
    echo "ARCHIVE_CORRUPT"
    exit 5
fi

# Gzip formats were integrity-checked above; a plain (or unknown-extension)
# file has had NO verification yet, and this is the last moment before the
# schema drop. A head-of-file shape check catches the wrong file entirely —
# an HTML error page, a tarball, a log — though not a tail-truncated dump
# (ON_ERROR_STOP catches those unless the cut lands on a statement boundary).
case "$INPUT_FILE" in
    *.enc|*.sql.gz) : ;;
    *)
        if ! grep -qiE '^(--|SET |CREATE |INSERT |COPY |ALTER |BEGIN|START |\\)' < <(head -n 50 "$SQL_TMP"); then
            info "✗ File does not look like SQL (no dump header or SQL statement in the first 50 lines). Database untouched."
            echo "ARCHIVE_CORRUPT"
            exit 5
        fi
        ;;
esac
info "✓ Archive verified and staged ($(ls -lh "$SQL_TMP" | awk '{print $5}')) in $STAGE_DIR."

TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# --- Stage 1b: refuse a dump this server is too old to load --------------------
# pg_dump emits the settings and meta-commands of the version that WROTE the
# dump, and each major adds some. An 18 dump opens with a \restrict command and
# SET transaction_timeout; PostgreSQL 16 rejects the latter on line 13. That
# rejection would otherwise arrive after DROP SCHEMA, leaving the target with
# neither its old schema nor the new one — the one outcome this script's
# verify-before-destroy contract exists to prevent.
#
# Both numbers are knowable here, with nothing yet touched. Older-into-newer is
# allowed and is the normal upgrade direction (a PG 16 dump loads into 18); only
# newer-into-older is refused. The versions stand in the dump's first lines.
dump_major() { sed -n "s/^-- $1 version \([0-9]\{1,\}\).*/\1/p" < <(head -n 50 "$SQL_TMP") | head -1; }
DUMP_PG_MAJOR="$(dump_major 'Dumped by pg_dump')"
[ -n "$DUMP_PG_MAJOR" ] || DUMP_PG_MAJOR="$(dump_major 'Dumped from database')"
# -d postgres: with no database named, psql opens the one named after the user,
# and the site's own role has no database of its own name.
TARGET_VERSION_NUM=""
[ "$CHECK_ONLY" = true ] || TARGET_VERSION_NUM="$(psql -U "$DB_USER" -d postgres -tAc 'SHOW server_version_num' 2>/dev/null | tr -cd '0-9')"
if [ -n "$DUMP_PG_MAJOR" ] && [ -n "$TARGET_VERSION_NUM" ]; then
    TARGET_PG_MAJOR=$(( TARGET_VERSION_NUM / 10000 ))
    if [ "$DUMP_PG_MAJOR" -gt "$TARGET_PG_MAJOR" ]; then
        info "✗ This dump was written by PostgreSQL ${DUMP_PG_MAJOR}; this server is ${TARGET_PG_MAJOR}."
        info "  A newer dump uses syntax an older server rejects, so the load would fail"
        info "  part-way through. Nothing has been changed — the database is untouched."
        info "  Restore this onto PostgreSQL ${DUMP_PG_MAJOR} or newer."
        echo "RESTORE_SERVER_TOO_OLD ${DUMP_PG_MAJOR} ${TARGET_PG_MAJOR}"
        exit 8
    fi
fi

# --- Stage 1c: the dump holds what a backup holds, and nothing else ------------
# _dump_check.php reads the whole file and writes the one that is loaded: the
# same statements, without the ownership ones (the hand-over after the load
# gives everything to the site's role) and without the file's own \restrict
# pair. No reader, no restore.
DUMP_CHECK="$TOOLS_DIR/_dump_check.php"
if [ ! -f "$DUMP_CHECK" ] || ! command -v php >/dev/null 2>&1; then
    info "✗ The dump cannot be read before it is loaded: $( [ -f "$DUMP_CHECK" ] && echo 'php is not installed' || echo "$DUMP_CHECK is missing"). Database untouched."
    echo "RESTORE_USAGE_ERROR"
    exit 1
fi
CHECK_ARGS=(--in "$SQL_TMP" --roles "$STAGE_DIR/roles")
[ "$CHECK_ONLY" = true ] || CHECK_ARGS+=(--out "$STAGE_DIR/checked.sql")
[ "$ALLOW_UNLISTED" = false ] || CHECK_ARGS+=(--allow-unlisted)
CHECK_RC=0
CHECK_SAID="$(php -n -d memory_limit=1G -d display_errors=stderr "$DUMP_CHECK" "${CHECK_ARGS[@]}")" || CHECK_RC=$?
case "$CHECK_RC" in
    0)  info "✓ The dump was read whole: ${CHECK_SAID}." ;;
    3)  info "✗ This dump holds more than a backup's tables and rows, and is not loaded. Database untouched."
        info "$CHECK_SAID"
        info "  A person at a shell can load it anyway, as a database user with no other rights on this server:"
        info "    bash $0 $( [ "$CHECK_ONLY" = true ] && echo DATABASE || printf '%q' "$DB_NAME") $(printf '%q' "$INPUT_FILE")$( [ -z "$KEY_FILE" ] || printf ' --key-file %q' "$KEY_FILE") --allow-unlisted"
        echo "RESTORE_DUMP_REFUSED"
        exit 12 ;;
    4)  info "✗ This dump cannot be loaded safely: ${CHECK_SAID}. Database untouched."
        echo "RESTORE_DUMP_REFUSED"
        exit 12 ;;
    6)  info "✗ The dump was not read: ${CHECK_SAID}."
        stage_failed ;;
    *)  info "✗ This dump is damaged: ${CHECK_SAID:-it could not be read}. Database untouched."
        echo "ARCHIVE_CORRUPT"
        exit 5 ;;
esac
if [ "$CHECK_ONLY" = true ]; then
    echo "RESTORE_CHECK_OK"
    exit 0
fi
mv "$STAGE_DIR/checked.sql" "$SQL_TMP" || stage_failed

# --- Stage 1d: every role the dump names exists before anything is dropped -----
# A dump carries each object's privileges (GRANT ... TO) but never the roles they
# name: roles belong to the server, not to one database. On a server that lacks
# one, the first statement naming it stops the load under ON_ERROR_STOP, after
# the schema drop. A site with the mailbox plugin grants to its iemap_* role, so
# without this such a dump restores only onto the server it came from.
#
# The reader wrote the names down, with nothing touched yet, and each role this
# server lacks is created unable to log in. It receives exactly what the dump
# grants it. A dump holds no password, so anything that logs in as the role needs
# its login set again (the mailbox plugin's installer does this for iemap_* on
# every run); the log names each role created. A --db-user that may not create
# roles is refused here, with the database untouched.

# In the two questions below psql's words are kept for the message when it fails. When it answers,
# a warning (a collation version mismatch after a system upgrade) can come before the answer, so
# the answer is the last line.
ROLES_CREATED=()
while IFS= read -r ROLE; do
    [ -n "$ROLE" ] || continue
    if ! ROLE_EXISTS=$(printf "SELECT 1 FROM pg_roles WHERE rolname = :'r';\n" \
            | psql -U "$DB_USER" -d postgres -tA -v ON_ERROR_STOP=1 -v r="$ROLE" 2>&1); then
        info "✗ Could not query PostgreSQL: $ROLE_EXISTS"
        echo "DB_UNREACHABLE"
        exit 7
    fi
    [ "${ROLE_EXISTS##*$'\n'}" = "1" ] && continue
    if ! printf 'CREATE ROLE :"r" NOLOGIN;\n' \
            | psql -U "$DB_USER" -d postgres -qA -v ON_ERROR_STOP=1 -v r="$ROLE" 1>&2; then
        info "✗ The dump names the role '$ROLE', which this server lacks, and '$DB_USER'"
        info "  may not create it. Nothing has been changed — the database is untouched."
        info "  Create the role (CREATE ROLE ... NOLOGIN) or restore as a user that may."
        echo "RESTORE_ROLE_MISSING"
        exit 9
    fi
    ROLES_CREATED+=("$ROLE")
done < "$STAGE_DIR/roles"
for ROLE in "${ROLES_CREATED[@]}"; do
    info "⚠️  Created role '$ROLE' without login: the dump grants it privileges and this"
    info "   server lacked it. If something logs in as it, set that again:"
    info "   ALTER ROLE \"$ROLE\" LOGIN PASSWORD '...';"
done

# --- Stage 2: (removed) ---------------------------------------------------------
#
# THERE IS NO PRE-RESTORE SAFETY DUMP, and that is a decision rather than an
# omission (owner, 2026-08-30).
#
# A restore happens because the current state is wrong. Saving a copy of it
# first preserves precisely the thing the operator has decided to discard, and
# then keeps it — a full copy of the database, per restore, for ever, on a
# machine whose disk is sized for backups rather than for regret. The operator
# already approved a statement that says in words that anything written since
# the archive was taken is gone.
#
# What is genuinely given up: a load that fails PART WAY leaves the old database
# already dropped and the new one incomplete (RESTORE_LOAD_FAILED below), and
# there is now nothing on the machine to put back. The answer to that is the
# archive itself, which is still there and can be retried — and on a managed
# node the chain it came from is still on the shelf. It is a real cost, taken
# knowingly, in exchange for not keeping a second copy of every database around
# to protect against a case the operator has already been shown and accepted.

# --- Stage 3: close the database, replace schema, load --------------------------
#
# Nothing but this restore may write to the database while it is replaced. A
# page served or a scheduled task run during the load writes rows the dump then
# collides with: a logged error took id 1 of err_general_errors, the primary key
# could not be built, and the load stopped with the schema already dropped
# (B24). A site connects as a superuser, so no connection limit keeps it out,
# and a session cannot close its own database to others. So the database is
# renamed out of the way: whatever asks for it by its name finds nothing and
# writes nothing. The load works on the other name (LOAD_DB), and the database
# goes back under its own name once it is whole, or as it is if the load fails.
WORK_DB="${DB_NAME:0:50}__restoring"
LOAD_DB="$DB_NAME"
db_rename() {  # FROM TO: end every session on FROM, then rename it; one that slips in between is ended again
    local i
    for i in 1 2 3 4 5 6 7 8 9 10; do
        # A pause for the ended sessions to go, taken only when one was ended.
        printf '%s\n' "SELECT pg_sleep(0.5) FROM (SELECT count(*) AS n FROM (SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :'from' AND pid <> pg_backend_pid()) ended) c WHERE n > 0;" \
            'ALTER DATABASE :"from" RENAME TO :"to";' \
            | psql -U "$DB_USER" -d postgres -qA -v ON_ERROR_STOP=1 -v from="$1" -v to="$2" >/dev/null 2>&1 && return 0
        sleep 1
    done
    return 1
}
put_back_database() {
    [ "$LOAD_DB" = "$WORK_DB" ] || return 0
    if db_rename "$WORK_DB" "$DB_NAME"; then
        LOAD_DB="$DB_NAME"
    else
        info "✗ The database is still named '$WORK_DB'. Rename it back to '$DB_NAME' before the site is used:"
        info "  ALTER DATABASE \"$WORK_DB\" RENAME TO \"$DB_NAME\";"
    fi
}

# Checked probe: a connectivity/auth failure here must NOT read as "database
# absent" — that path runs createdb and misreports a connection problem as a
# load failure. Nothing is destroyed either way, but the marker must be honest.
if ! DB_EXISTS=$(psql -U "$DB_USER" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='$DB_NAME'" 2>&1); then
    info "✗ Could not query PostgreSQL: $DB_EXISTS"
    echo "DB_UNREACHABLE"
    exit 7
fi
DB_EXISTS="${DB_EXISTS##*$'\n'}"
# A restore stopped where no trap runs (killed) leaves the database under the
# work name. With nothing under the site's own name, it is that database, and
# this restore replaces it. With both, which is the site's is not guessed.
WORK_EXISTS="$(printf '%s\n' "SELECT 1 FROM pg_database WHERE datname = :'w';" \
    | psql -U "$DB_USER" -d postgres -tA -v w="$WORK_DB" 2>/dev/null || true)"
if [ "$WORK_EXISTS" = "1" ]; then
    if [ "$DB_EXISTS" = "1" ]; then
        info "✗ Both '$DB_NAME' and '$WORK_DB' exist: an earlier restore was stopped part way."
        info "  Nothing was touched. Drop whichever is not the site's, then restore again."
        echo "RESTORE_DB_BUSY"
        exit 8
    fi
    info "↩ An earlier restore was stopped part way; its database '$WORK_DB' is the one replaced."
    LOAD_DB="$WORK_DB"
fi
# --- The user the dump is loaded as --------------------------------------------
# postgres may run any program on this server, and a table can carry an
# expression, so the dump is not loaded as postgres, whatever the read above let
# through. It is loaded by a user made here: no right but the database being
# filled, a password nobody else sees, dead after two days if this run is
# killed, dropped at the end. Everything after the load that reads or writes the
# restored tables runs as it too. A caller that is not the superuser (the backup
# verifier, as the site's own role) loads as itself: it has no more rights to
# take away. It signs in over localhost, as every site does.
OWN_ROLE=true
[ "$(psql -U "$DB_USER" -d postgres -tAc "SELECT rolsuper FROM pg_roles WHERE rolname = current_user" 2>/dev/null | tail -n1)" != "t" ] || OWN_ROLE=false
random_hex() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
load_psql() {
    if [ "$OWN_ROLE" = true ]; then
        psql -U "$DB_USER" "$@"
    else
        PGPASSWORD="$LOAD_PASSWORD" PGPASSFILE=/nonexistent/pgpass PGHOST="${PGHOST:-localhost}" psql -w -U "$LOAD_ROLE" "$@"
    fi
}
# What the user came to own goes to $1, its grants go, and it goes. REASSIGN and
# DROP OWNED run none of the objects they touch.
end_load_role() {  # [NEW OWNER]
    [ -n "$LOAD_ROLE" ] || return 0
    local role="$LOAD_ROLE"
    if printf '%s\n' 'REASSIGN OWNED BY :"l" TO :"o";' 'DROP OWNED BY :"l";' \
            | psql -U "$DB_USER" -d "${LOAD_DB:-postgres}" -qA -v ON_ERROR_STOP=1 -v l="$role" -v o="${1:-$DB_USER}" --single-transaction 1>&2 \
        && printf 'DROP ROLE :"l";\n' | psql -U "$DB_USER" -d postgres -qA -v ON_ERROR_STOP=1 -v l="$role" 1>&2; then
        LOAD_ROLE=""
        return 0
    fi
    info "⚠ The database user this restore loaded as, '$role', is still there. It cannot sign in after two days, and a later restore of this database drops it."
    LOAD_ROLE=""
    return 1
}
if [ "$OWN_ROLE" = false ]; then
    LOAD_PASSWORD="$(random_hex 24)"
    LOAD_ROLE="jy_restore_$(random_hex 6)"
    if [ "${#LOAD_PASSWORD}" -ne 48 ] || [ "${#LOAD_ROLE}" -ne 23 ] \
        || ! printf '%s\n' "SET log_statement = 'none';" "SET log_min_error_statement = 'panic';" \
            'CREATE ROLE :"l" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD '":'p' VALID UNTIL :'u';" \
            | psql -U "$DB_USER" -d postgres -qA -v ON_ERROR_STOP=1 -v l="$LOAD_ROLE" -v u="$(date -u -d '+2 days' '+%Y-%m-%d %H:%M:%S+00')" \
                -f <(printf '\\set p %s\n' "$LOAD_PASSWORD") -f - 1>&2; then
        LOAD_ROLE=""
        info "✗ The database user to load the dump as could not be made. Database untouched."
        echo "DB_UNREACHABLE"
        exit 7
    fi
fi
# Proved before anything is dropped: it signs in, and this psql can shut its own
# commands (one from before August 2025 cannot).
RESTRICT_KEY="$(random_hex 24)"
if ! LOAD_SAID="$(load_psql -d postgres -qtA -v ON_ERROR_STOP=1 -c "\\restrict $RESTRICT_KEY" -c 'SELECT 1' 2>&1)" || [ "${LOAD_SAID##*$'\n'}" != "1" ]; then
    info "✗ The database user to load the dump as cannot sign in, or this psql is too old to load one safely (it needs \\restrict). Database untouched."
    info "  $LOAD_SAID"
    echo "DB_UNREACHABLE"
    exit 7
fi

# The recovery key this site has proven. Backups and the encrypted data root
# are sealed to it, and it changes only by its rotation ceremony: a dump taken
# before a rotation names the key rotated away from (perhaps because it may
# have been seen), and loaded as it is, the site would seal its next backups
# to that key, and its management node would re-seal every machine's
# break-glass copy to it. So it is put back after the load. A key that is not
# proven (none yet, or one being rotated to) gives way to the dump's.
# A load that fails has dropped the settings already, and may have put the
# backup's in their place. So the drop notes what this restore keeps, this key
# and the id counters below, in the database's comment: the next try reads it,
# and a load that ends well takes it away and puts back the comment the database
# had. A key proven later than the note was written (the site was mended another
# way, and its key rotated) wins over it: both times are read off the database's
# clock, in its time zone, which is how the settings are stamped.
RESTORE_NOTE="(SELECT substr(shobj_description(oid, 'pg_database'), 14)::json FROM pg_database
    WHERE datname = current_database() AND shobj_description(oid, 'pg_database') LIKE 'restore note {%')"
KEPT_KEY=""; KEPT_PROOF=""
recovery_key_settings() {  # -> "KEY|PROOF|WHEN IT WAS LAST SET" from LOAD_DB, or nothing
    load_psql -d "$LOAD_DB" -tA -F '|' -c "SELECT
        (SELECT stg_value FROM public.stg_settings WHERE stg_name = 'backup_recovery_public_key'),
        (SELECT stg_value FROM public.stg_settings WHERE stg_name = 'backup_recovery_public_key_proven_fpr'),
        (SELECT floor(extract(epoch FROM max(stg_update_time))) FROM public.stg_settings WHERE stg_name IN ('backup_recovery_public_key', 'backup_recovery_public_key_proven_fpr'))" 2>/dev/null || true
}
key_is_proven() {  # KEY PROOF. A key has some 1,600 letters; one no command could be given is none.
    [[ "$1" =~ ^[A-Za-z0-9+/=]+$ ]] && [ "${#1}" -le 10000 ] && [ "$(printf '%s' "$1" | base64 -d 2>/dev/null | sha256sum | awk '{ print $1 }')" = "$2" ]
}
if [ "$DB_EXISTS" = "1" ] || [ "$LOAD_DB" = "$WORK_DB" ]; then
    # Lent this one read, which ends with the schema. The table is the site's to
    # shape, so it is not read as postgres either.
    [ "$OWN_ROLE" = true ] || printf '%s\n' 'GRANT CONNECT ON DATABASE :"d" TO :"l";' 'GRANT USAGE ON SCHEMA public TO :"l";' 'GRANT SELECT ON TABLE public.stg_settings TO :"l";' \
        | psql -U "$DB_USER" -d "$LOAD_DB" -qA -v d="$LOAD_DB" -v l="$LOAD_ROLE" >/dev/null 2>&1 || true
    IFS='|' read -r CUR_KEY CUR_PROOF CUR_TIME < <(recovery_key_settings) || true
    CUR_KEY="$(printf '%s' "${CUR_KEY:-}" | tr -d '[:space:]')"
    if key_is_proven "$CUR_KEY" "${CUR_PROOF:-}"; then
        KEPT_KEY="$CUR_KEY"; KEPT_PROOF="$CUR_PROOF"
    fi
    IFS='|' read -r NOTE_KEY NOTE_PROOF NOTE_TIME < <(psql -U "$DB_USER" -d "$LOAD_DB" -tA -F '|' -c "SELECT n->>'key', n->>'proof', n->>'at' FROM (SELECT $RESTORE_NOTE AS n) a" 2>/dev/null) || true
    if key_is_proven "${NOTE_KEY:-}" "${NOTE_PROOF:-}" && [[ "${NOTE_TIME:-}" =~ ^[0-9]{1,12}$ ]] \
        && { [ -z "$KEPT_KEY" ] || ! [[ "${CUR_TIME:-}" =~ ^[0-9]{1,12}$ ]] || [ "$CUR_TIME" -le "$NOTE_TIME" ]; }; then
        KEPT_KEY="$NOTE_KEY"; KEPT_PROOF="$NOTE_PROOF"
    fi
fi
keep_recovery_key() {
    [ -n "$KEPT_KEY" ] || return 0
    local loaded loaded_fpr
    IFS='|' read -r loaded _ < <(recovery_key_settings) || true
    loaded="$(printf '%s' "${loaded:-}" | tr -d '[:space:]')"
    [ "$loaded" = "$KEPT_KEY" ] && return 0
    loaded_fpr="$(printf '%s' "$loaded" | base64 -d 2>/dev/null | sha256sum | awk '{ print $1 }')"
    if printf '%s\n' \
        "UPDATE public.stg_settings SET stg_value = :'k', stg_update_time = now() WHERE stg_name = 'backup_recovery_public_key';" \
        "INSERT INTO public.stg_settings (stg_name, stg_value, stg_group_name) SELECT 'backup_recovery_public_key', :'k', 'backups' WHERE NOT EXISTS (SELECT 1 FROM public.stg_settings WHERE stg_name = 'backup_recovery_public_key');" \
        "UPDATE public.stg_settings SET stg_value = :'p', stg_update_time = now() WHERE stg_name = 'backup_recovery_public_key_proven_fpr';" \
        "INSERT INTO public.stg_settings (stg_name, stg_value, stg_group_name) SELECT 'backup_recovery_public_key_proven_fpr', :'p', 'backups' WHERE NOT EXISTS (SELECT 1 FROM public.stg_settings WHERE stg_name = 'backup_recovery_public_key_proven_fpr');" \
        | load_psql -d "$LOAD_DB" -qA -v ON_ERROR_STOP=1 -v k="$KEPT_KEY" -v p="$KEPT_PROOF" --single-transaction 1>&2; then
        info "🔑 Kept this site's recovery key ${KEPT_PROOF:0:16}. The backup names $( [ -n "$loaded" ] && printf '%s, a key it was rotated from' "${loaded_fpr:0:16}" || printf 'none')."
    else
        info "⚠ The backup's recovery key ${loaded_fpr:0:16} could not be replaced with this site's own ${KEPT_PROOF:0:16}."
        info "  Backups will be sealed to the backup's key until the recovery key is rotated again on the Backups page."
    fi
}

# What an id was given to does not go back with the database: the Fortress
# anchor's list of files, a stored object's name, a payment's reference, a log.
# A backup sets every id counter back to when it was taken, so the next rows
# would get ids those still name. The counters are read once the database is
# closed, and after the load each one the backup holds further back goes on from
# where it had come. A counter past the middle of what it can count to is not
# carried over: a site that broke that way must be mended by its restore.
# What a load that failed left in the note (RESTORE_NOTE) counts too.
# Drive's change log is left out: a device that has read further than its counter
# (drive_changes) looks at everything again, and so finds what the restore changed,
# if it asks before the log has come that far again.
ID_COUNTERS=""
read_id_counters() {
    if ! ID_COUNTERS="$(psql -U "$DB_USER" -d "$LOAD_DB" -tA -c "SELECT json_object_agg(n, v) FROM (SELECT n, max(v) AS v FROM (
            SELECT sequencename::text AS n, last_value AS v FROM pg_sequences
                WHERE schemaname = 'public' AND increment_by > 0 AND last_value > 0 AND last_value < least(max_value, 1000000000000) / 2
                    AND sequencename <> 'fch_file_changes_fch_file_change_id_seq'
            UNION ALL
            SELECT k.key, k.value::bigint FROM json_each_text($RESTORE_NOTE->'counters') k
        ) a GROUP BY n) b" 2>/dev/null | tail -n1)"; then
        info "⚠ The id counters of the database being replaced could not be read (is its comment one of this script's?): new rows may get ids that rows made after this backup had."
    fi
    [[ "$ID_COUNTERS" == "{"*"}" ]] || ID_COUNTERS=""
    # One argument of a command holds 128 KB: some 2,000 counters, where a full site has 300.
    local LC_ALL=C   # counted in bytes
    if [ "${#ID_COUNTERS}" -gt 100000 ]; then
        info "⚠ This database has too many id counters to carry over: new rows may get ids that rows made after this backup had."
        ID_COUNTERS=""
    fi
}
keep_id_counters() {
    [ -n "$ID_COUNTERS" ] || return 0
    local moved
    if moved="$(printf '%s\n' "SELECT count(setval(format('public.%I', s.sequencename)::regclass, k.value::bigint)) FROM pg_sequences s
            JOIN json_each_text(:'c'::json) k ON k.key = s.sequencename
            WHERE s.schemaname = 'public' AND s.increment_by > 0 AND k.value::bigint > coalesce(s.last_value, 0) AND k.value::bigint < s.max_value / 2;" \
            | load_psql -d "$LOAD_DB" -tA -v ON_ERROR_STOP=1 -v c="$ID_COUNTERS")"; then
        moved="${moved##*$'\n'}"
        [ "${moved:-0}" -gt 0 ] 2>/dev/null && info "🔢 Moved ${moved} id counter(s) on to where the replaced database had come, so no id is given out twice."
    else
        info "⚠ The id counters could not be moved on: new rows may get ids that rows made after this backup had."
    fi
    return 0
}
# What the drop writes down for the next try, should this load fail, with the
# comment it takes the place of: the whole statement, on one line.
note_statement() {
    [ -n "$KEPT_KEY$ID_COUNTERS" ] || return 0
    printf '%s\n' "SELECT format('COMMENT ON DATABASE %I IS %L;', current_database(), 'restore note ' || json_build_object(
            'at', floor(extract(epoch FROM localtimestamp)), 'key', :'k'::text, 'proof', :'p'::text, 'counters', :'c'::json,
            'was', CASE WHEN was LIKE 'restore note {%' THEN $RESTORE_NOTE->>'was' ELSE was END))
            FROM (SELECT shobj_description(oid, 'pg_database') AS was FROM pg_database WHERE datname = current_database()) a;" \
        | psql -U "$DB_USER" -d "$LOAD_DB" -qtA -v ON_ERROR_STOP=1 -v k="$KEPT_KEY" -v p="$KEPT_PROOF" -v c="${ID_COUNTERS:-{\}}" 2>/dev/null | tail -n1 \
        || info "⚠ What this restore keeps could not be noted on the database: should this load fail, the next try will not know the id counters or the recovery key."
}
drop_note() {
    printf '%s\n' "SELECT format('COMMENT ON DATABASE %I IS %L', current_database(), n->>'was') FROM (SELECT $RESTORE_NOTE AS n) a WHERE n IS NOT NULL \\gexec" \
        | psql -U "$DB_USER" -d "$LOAD_DB" -qA -v ON_ERROR_STOP=1 1>&2 \
        || info "⚠ The note this restore left in the database's comment is still there. Take it away before the recovery key is rotated: COMMENT ON DATABASE \"$DB_NAME\" IS NULL;"
}
# The drop below holds a lock on every table, index, constraint and default
# until it ends: about 5,300 for a full site, where a stock PostgreSQL has room
# for some 10,000 among all its databases. Past that the drop fails, and so does
# any other statement there that needs a lock. So one is dropped at a time.
# The turn is waited for BEFORE the database is closed: a wait costs time, never
# a site that is down. PostgreSQL's own folder stands for the server: every
# account can open it and nobody writes to it. A drop takes seconds; without the
# folder, or after two minutes, this one goes ahead unqueued.
TURN=""
if [ "$DB_EXISTS" = "1" ] || [ "$LOAD_DB" = "$WORK_DB" ]; then
    TURN_AT=/var/lib/postgresql
    if [ -r "$TURN_AT" ] && command -v flock >/dev/null 2>&1 && exec {TURN}<"$TURN_AT"; then
        if ! flock -n "$TURN"; then
            info "⏳ Another database on this server is being replaced; waiting for it..."
            flock -w 120 "$TURN" || info "⚠ Still being replaced after two minutes; going ahead."
        fi
    fi
fi
if [ "$DB_EXISTS" = "1" ]; then
    info "🔒 Closing '$DB_NAME' to everything but this restore (renamed '$WORK_DB' for the load)..."
    if ! db_rename "$DB_NAME" "$WORK_DB"; then
        info "✗ '$DB_NAME' could not be closed: something kept connecting to it. Nothing was touched."
        echo "RESTORE_DB_BUSY"
        exit 8
    fi
    LOAD_DB="$WORK_DB"
fi
if [ "$LOAD_DB" = "$WORK_DB" ]; then
    read_id_counters
    NOTE="$(note_statement)"
    info "🧹 Replacing schema (DROP SCHEMA public CASCADE; CREATE SCHEMA public)..."
    # Everybody may look names up in public, as in any new database: a dump says
    # nothing of it, only that a site had taken it away.
    if ! printf '%s\n' 'DROP SCHEMA public CASCADE;' 'CREATE SCHEMA public AUTHORIZATION :"l";' 'GRANT USAGE ON SCHEMA public TO PUBLIC;' 'GRANT CONNECT ON DATABASE :"d" TO :"l";' \
                ${NOTE:+"$NOTE"} \
            | psql -U "$DB_USER" -d "$LOAD_DB" -qA -v ON_ERROR_STOP=1 --single-transaction -v l="${LOAD_ROLE:-$DB_USER}" -v d="$LOAD_DB" 1>&2; then
        info "✗ Schema replace failed. Load not attempted."
        echo "RESTORE_LOAD_FAILED"
        exit 6
    fi
    # What a killed restore of this database left: its user owned only what was
    # just dropped, and its days are over.
    if [ "$OWN_ROLE" = false ]; then
        while IFS= read -r OLD_ROLE; do
            [ -n "$OLD_ROLE" ] || continue
            printf '%s\n' 'DROP OWNED BY :"o";' 'DROP ROLE :"o";' | psql -U "$DB_USER" -d "$LOAD_DB" -qA -v ON_ERROR_STOP=1 -v o="$OLD_ROLE" >/dev/null 2>&1 || true
        done < <(psql -U "$DB_USER" -d postgres -tAc "SELECT rolname FROM pg_roles WHERE rolname ~ '^jy_restore_[0-9a-f]{12}\$' AND rolvaliduntil < now()" 2>/dev/null)
    fi
    [ -z "$TURN" ] || exec {TURN}<&-
else
    info "🏗️  Database '$DB_NAME' does not exist — creating it (as '$WORK_DB' until it is loaded)."
    if ! createdb -T template0 -U "$DB_USER" "$WORK_DB" 1>&2 \
        || ! printf '%s\n' 'ALTER SCHEMA public OWNER TO :"l";' 'GRANT CONNECT ON DATABASE :"d" TO :"l";' \
            | psql -U "$DB_USER" -d "$WORK_DB" -qA -v ON_ERROR_STOP=1 -v l="${LOAD_ROLE:-$DB_USER}" -v d="$WORK_DB" 1>&2; then
        info "✗ Could not create database '$DB_NAME'."
        echo "RESTORE_LOAD_FAILED"
        exit 6
    fi
    LOAD_DB="$WORK_DB"
fi

# A backup run records itself as running before it dumps the database, so
# every dump holds the run that took it as running, and any run that was
# stopped before it recorded an end. None of them is running on this machine,
# and nothing here would ever finish them: the site listed the backup that made
# it as in progress for ever. The run a chain restore names (--restored-run,
# from its manifest: chain, run, level, bytes, when it was recorded) took the
# dump: its archive is the one just loaded, so it is recorded as finished,
# taken on the server that made it. It is the newest row running at or before
# that time: the dump holds no row newer than its own run, and one machine runs
# one backup at a time. Every other running row is marked never finished.
RESTORED_RUN="${RESTORED_RUN:-}"
settle_running_backups() {
    local has rc rs rl rb rt kind message settled others
    has="$(load_psql -d "$LOAD_DB" -tAc "SELECT to_regclass('public.bkh_backup_history') IS NOT NULL" 2>/dev/null || true)"
    [ "$has" = "t" ] || return 0
    settled=0
    if [ -n "$RESTORED_RUN" ]; then
        IFS=: read -r rc rs rl rb rt <<< "$RESTORED_RUN"
        if [[ "$rc" =~ ^chain-[0-9_]+$ && "$rs" =~ ^[0-9]+$ && "$rl" =~ ^[0-9]+$ && "$rb" =~ ^[0-9]+$ && "$rt" =~ ^[0-9]+$ ]]; then
            kind="Incremental"; [ "$rl" = "0" ] && kind="Full"
            message="${kind} run ${rs} of ${rc}, taken while the server that made it ran it. This database was restored from it, so it finished there"
            settled="$(load_psql -d "$LOAD_DB" -tA -v ON_ERROR_STOP=1 -v c="$rc" -v s="$rs" -v b="$rb" -v t="$rt" -v m="$message" <<'SQL' 2>/dev/null || true
WITH run AS (
    SELECT bkh_backup_history_id FROM public.bkh_backup_history
    WHERE bkh_outcome = 'running' AND bkh_start_time <= (to_timestamp(:'t'::bigint) AT TIME ZONE 'UTC')
    ORDER BY bkh_start_time DESC LIMIT 1
), done AS (
    UPDATE public.bkh_backup_history SET bkh_outcome = 'success', bkh_chain_id = :'c', bkh_chain_seq = :'s'::int,
        bkh_bytes = :'b'::bigint, bkh_finish_time = (to_timestamp(:'t'::bigint) AT TIME ZONE 'UTC'),
        bkh_upload_time = (to_timestamp(:'t'::bigint) AT TIME ZONE 'UTC'), bkh_message = :'m'
    WHERE bkh_backup_history_id IN (SELECT bkh_backup_history_id FROM run)
    RETURNING 1
)
SELECT count(*) FROM done;
SQL
)"
        fi
    fi
    others="$(load_psql -d "$LOAD_DB" -tA -v ON_ERROR_STOP=1 <<'SQL' 2>/dev/null || true
WITH done AS (
    UPDATE public.bkh_backup_history SET bkh_outcome = 'failed', bkh_finish_time = (now() AT TIME ZONE 'UTC'),
        bkh_message = 'Never finished: it was running when the backup this database was restored from was taken, and it did not run on this machine'
    WHERE bkh_outcome = 'running'
    RETURNING 1
)
SELECT count(*) FROM done;
SQL
)"
    [ "${settled:-0}" -gt 0 ] 2>/dev/null && info "🧾 Recorded the backup this database came from (${RESTORED_RUN%%:*}) as finished."
    [ "${others:-0}" -gt 0 ] 2>/dev/null && info "🧾 Marked ${others} other backup run(s) the dump held as running as never finished."
    return 0
}

# The site DB_NAME belongs to is the one whose config names it as dbname, never
# a config found by path or by guess: on a host with several sites, another
# site's config would hand this database to another site's role. Sets SITE_CFG
# (empty when no site names it: a rehearsal copy under another name) and
# SITE_CFG_KEY, dbname or dbname_test. The literals are read as PHP reads them
# (_config_value.php); an engine run from a copy without its reader (a tools
# copy that took only sysadmin_tools) reads the identifiers with sed, which the
# names here (database and role names, never a password) are safe for.
CONFIG_READER="$TOOLS_DIR/../install_tools/_config_value.php"
read_literal() {  # FILE NAME
    if [ -f "$CONFIG_READER" ]; then
        php "$CONFIG_READER" "$1" "$2" 2>/dev/null
    else
        sed -n "s/^[[:space:]]*\$this->settings\['$2'\][[:space:]]*=[[:space:]]*'\([^']*\)'.*/\1/p" "$1" 2>/dev/null | head -n 1
    fi
}
site_config_of_database() {
    local cfg key
    SITE_CFG=""; SITE_CFG_KEY=""
    for cfg in /var/www/html/*/config/Globalvars_site.php; do
        [ -r "$cfg" ] || continue
        for key in dbname dbname_test; do
            if [ "$(read_literal "$cfg" "$key")" = "$DB_NAME" ]; then
                SITE_CFG="$cfg"; SITE_CFG_KEY="$key"
                return 0
            fi
        done
    done
}

# Every secret setting, and every other sealed value, is sealed with the
# secret_box_key of the site it was written on, and a database dump does not
# carry it (config/Globalvars_site.php does). Loaded on a site with another
# key, they will not open: the site reads them as unset. The key canary says
# so after the load. The restore has succeeded either way, so this only warns,
# loudly, with the remedy.
check_secret_key() {
    local public_html state
    site_config_of_database
    [ -n "$SITE_CFG" ] || return 0
    public_html="$(dirname "$(dirname "$SITE_CFG")")/public_html"
    [ -f "${public_html}/includes/PathHelper.php" ] && command -v php >/dev/null 2>&1 || return 0
    # Only for the site's own database: a restore into another (a backup
    # verification's scratch copy) is not what the site's code would read.
    state="$(php -r 'require $argv[1] . "/includes/PathHelper.php"; if ((string)Globalvars::get_instance()->get_setting("dbname", false, true) !== $argv[2]) { echo "other"; exit; } try { echo SecretBox::canaryState(); } catch (Throwable $e) { echo "unknown"; }' \
        "$public_html" "$DB_NAME" 2>/dev/null 9>&- 8>&- | tail -n1)"
    if [ "$state" = "dead" ]; then
        info "⚠ The restored database's sealed values do not open with this site's secret_box_key:"
        info "  it came from a site with another key. Its secret settings (mail, payment and API"
        info "  credentials) will read as unset. Restore it with the key it was sealed with:"
        info "  restore_chain.sh --adopt-secret-key, or put that site's secret_box_key in"
        info "  config/Globalvars_site.php."
        echo "RESTORE_SECRET_KEY_MISMATCH"
    fi
}

# The site's own role owns the restored database and everything in it
# (mail_access_hardening WP4, Q4): the dump's owner was taken out at stage 1c
# and the load's own user made it all, so what that user owns is handed over in
# one statement. The role is the one the site's config names (joinery_{site}); a
# database no site names (a rehearsal copy) goes to the restorer. A failure here
# is said and does not undo the restore: the data is whole, and site_db_role.sh
# re-asserts ownership on its next run.
REOWN_FAILED=false
ROLE_REPAIR_SITE=""
hand_over() {
    if [ "$OWN_ROLE" = true ]; then
        info "ℹ Restored as '$DB_USER', which owns what it created."
        return 0
    fi
    # A site's test database (dbname_test) counts too: left owned by the
    # restorer, the test runner, as the role, could not drop it on its next
    # rebuild.
    local role="" site_cfg
    [ -f "$CONFIG_READER" ] || info "ℹ ${CONFIG_READER} is not beside this engine; the site's config is read with sed for the hand-over."
    site_config_of_database
    site_cfg="$SITE_CFG"
    if [ -z "$site_cfg" ]; then
        info "ℹ No site names '$DB_NAME' as its database: it stays owned by '$DB_USER'."
        end_load_role "$DB_USER" || REOWN_FAILED=true
        return 0
    fi
    role="$(read_literal "$site_cfg" "dbusername${SITE_CFG_KEY#dbname}")"
    # A site still on postgres, or on a role this server lacks, is given its role
    # when this runs as root: site_db_role.sh creates it, hands the database over
    # and points the config at it.
    local site_name role_tool="$TOOLS_DIR/../install_tools/site_db_role.sh"
    site_name="$(basename "$(dirname "$(dirname "$site_cfg")")")"
    if [[ ! "$role" =~ ^joinery_[a-z0-9_]+$ ]] \
        || [ "$(psql -U "$DB_USER" -d postgres -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$role'" 2>/dev/null)" != "1" ]; then
        end_load_role "$DB_USER" || true
        # Run once the database is back under its name (below).
        if [ "$(id -u)" -eq 0 ] && [ -f "$role_tool" ]; then
            ROLE_REPAIR_SITE="$site_name"
        else
            info "✗ The site ($site_cfg) connects as '$role', which is not its own role on this server: the data is loaded but the site may not read it."
            info "  Run site_db_role.sh $site_name as root to create the role and hand the database over."
        fi
        REOWN_FAILED=true
        return 0
    fi
    if printf 'ALTER DATABASE :"d" OWNER TO :"r";\n' | psql -U "$DB_USER" -d postgres -qA -v ON_ERROR_STOP=1 -v d="$LOAD_DB" -v r="$role" 1>&2 \
        && end_load_role "$role"; then
        info "✓ The restored database and its objects are owned by '$role'."
    else
        info "✗ Could not hand the restored database to '$role': the data is loaded but the site cannot read it."
        info "  Run site_db_role.sh as root to hand it over."
        REOWN_FAILED=true
    fi
}

info "📥 Loading dump under ON_ERROR_STOP..."
if load_psql -d "$LOAD_DB" -v ON_ERROR_STOP=1 -c "\\restrict $RESTRICT_KEY" -f "$SQL_TMP" 1>&2; then
    keep_recovery_key
    keep_id_counters
    drop_note
    settle_running_backups
    # A dump carries no planner statistics: until ANALYZE, every table reads as
    # never analyzed and the site plans its queries blind (the nightly Database
    # maintenance task would catch it, up to a day later). The data is in, so a
    # failure here only warns. Quiet, because the user may not analyze the
    # server's own tables and PostgreSQL says so for each.
    info "📊 Analyzing the restored tables..."
    if ! load_psql -d "$LOAD_DB" -qA -c 'SET client_min_messages = error' -c 'ANALYZE' 1>&2; then
        info "⚠ ANALYZE did not complete; the nightly Database maintenance task will analyze these tables."
    fi
    hand_over
    put_back_database
    if [ "$LOAD_DB" != "$DB_NAME" ]; then
        echo "RESTORE_LOAD_FAILED"
        exit 6
    fi
    if [ -n "$ROLE_REPAIR_SITE" ]; then
        if bash "$TOOLS_DIR/../install_tools/site_db_role.sh" "$ROLE_REPAIR_SITE" 1>&2; then
            info "✓ '$ROLE_REPAIR_SITE' was given its own database role (site_db_role.sh)."
            REOWN_FAILED=false
        else
            info "✗ site_db_role.sh $ROLE_REPAIR_SITE failed: the data is loaded but the site may not read it."
        fi
    fi
    if [ "$REOWN_FAILED" = true ]; then
        # The data is whole and back under its name, but owned by a role the
        # site does not connect as: every query the site makes is refused until
        # site_db_role.sh runs. That is a failed restore, said as one.
        echo "RESTORE_OWNER_FAILED"
        exit 11
    fi
    check_secret_key
    info "✅ Restore of '$DB_NAME' complete."
    echo "RESTORE_OK"
    exit 0
else
    info "✗ Load failed under ON_ERROR_STOP — the restore did not complete cleanly."
    info "  The schema was replaced before the failure, and nothing was kept"
    info "  beforehand -- see stage 2. Retry this archive, or restore an earlier"
    info "  one: both are still on the shelf."
    echo "RESTORE_LOAD_FAILED"
    exit 6
fi
