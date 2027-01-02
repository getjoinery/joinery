#!/bin/bash
# @joinery-test
# name: backup_project_stream
# tier: db
# slow: true
# env: dev-only
# timeout: 300
# needs: []
# covers: [public_html/tests/lib/scratch_databases.sh, maintenance_scripts/sysadmin_tools/backup_project.sh, maintenance_scripts/sysadmin_tools/restore_project.sh, maintenance_scripts/sysadmin_tools/restore_database.sh, maintenance_scripts/sysadmin_tools/_dump_check.php, maintenance_scripts/sysadmin_tools/backup_database.sh, maintenance_scripts/sysadmin_tools/reconcile_site.sh, maintenance_scripts/sysadmin_tools/_backup_root_only_files.sh, maintenance_scripts/sysadmin_tools/host_runner_lock.sh, maintenance_scripts/install_tools/_pg_admin.sh, maintenance_scripts/install_tools/_config_value.php, maintenance_scripts/install_tools/_restore_guard.sh, maintenance_scripts/install_tools/_host_restrictions.sh]
#
# backup_project.sh stream mode: the standalone whole-site archive streams to
# stdout with NO copy of the site tree made on the way.
#
# Against a throwaway tree and a throwaway database:
#
#   - the streamed archive has the layout restore_project.sh reads: one
#     top-level directory, the dump at its root, project_files/ and
#     shape.json under it — and restore_project.sh --dry-run accepts it
#   - it holds the same project files and the same database as the written
#     archive file mode produces
#   - while the stream is flowing, the staging directory holds only the dump
#     and the small metadata — there is no project_files/ copy
#   - symbolic links keep their targets; excluded directories (vendor/,
#     backups/) are in neither archive
#   - the report is written after the stream and says TAR_RC/ENC_RC
#
# The in-place restore onto /var/www/html/PROJECT needs root and a vhost and
# belongs to the deploy tier on a real node, as backup_key_file_gate.sh notes.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/sysadmin_tools"
BACKUP="$TOOLS/backup_project.sh"
RESTORE="$TOOLS/restore_project.sh"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

# The database password the way the scripts themselves find it: read into the
# environment, never printed. The throwaway database is created and dropped
# with it.
# The site's own pair: a site on its own database role (site_db_role.sh) runs
# this gate as that role, which has CREATEDB and owns what it makes; a config
# still on postgres runs it as postgres. PGUSER goes to every -U below.
if [ -z "${PGPASSWORD:-}" ] && [ -f "$ROOT/config/Globalvars_site.php" ]; then
    PGPASSWORD="$(php "$ROOT/maintenance_scripts/install_tools/_config_value.php" "$ROOT/config/Globalvars_site.php" dbpassword 2>/dev/null)"
    PGUSER="$(php "$ROOT/maintenance_scripts/install_tools/_config_value.php" "$ROOT/config/Globalvars_site.php" dbusername 2>/dev/null)"
    export PGPASSWORD
    [ -n "$PGUSER" ] && export PGUSER
    # psql with no -d opens the database named after the user; the role has none.
    [ -n "$PGUSER" ] && export PGDATABASE=postgres
fi
if ! psql -U "${PGUSER:-postgres}" -c 'select 1' >/dev/null 2>&1; then
    # A machine with no PostgreSQL has nothing to test. One whose server answers
    # but refuses the sign-in has lost this gate's coverage: that is a failure.
    if pg_isready -q >/dev/null 2>&1; then
        echo "  FAIL: PostgreSQL is running but refuses ${PGUSER:-postgres} over the socket: $(psql -U "${PGUSER:-postgres}" -c 'select 1' 2>&1 | head -1)"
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
reclaim_scratch_databases jyps

PROJ="jyps_$$"
W=$(mktemp -d /tmp/jy_project_stream_gate_XXXXXX)
cleanup() {
    psql -U "${PGUSER:-postgres}" -c "DROP DATABASE IF EXISTS \"$PROJ\"" >/dev/null 2>&1
    chmod -R u+rwX "$W" 2>/dev/null; rm -rf "${W:?}"
}
trap cleanup EXIT
mkdir -p "$W/site/public_html/sub" "$W/site/config" "$W/site/vendor" "$W/site/backups" "$W/file" "$W/stream" "$W/x"

# A tree that says it is a container, so the vhost lookup is skipped.
cat > "$W/site/config/Globalvars_site.php" <<PHP
<?php
\$this->settings['deployment_environment'] = 'docker';
\$this->settings['dbusername'] = 'postgres';
\$this->settings['dbname'] = '$PROJ';
PHP
echo '<?php echo "hi";' > "$W/site/public_html/index.php"
head -c 3000000 /dev/urandom > "$W/site/public_html/sub/blob.bin"
echo "vendored" > "$W/site/vendor/lib.php"
echo "an earlier archive" > "$W/site/backups/old-20260101_000000.tar.gz.enc"
ln -s public_html/index.php "$W/site/link_to_index"
ln -s ./public_html "$W/site/link_to_dir"
ln "$W/site/public_html/index.php" "$W/site/public_html/index_hardlink.php"

psql -U "${PGUSER:-postgres}" -c "CREATE DATABASE \"$PROJ\" TEMPLATE template0" >/dev/null 2>&1
psql -U "${PGUSER:-postgres}" -d "$PROJ" -c "CREATE TABLE t (id int, name text); INSERT INTO t VALUES (1,'one'),(2,'two')" >/dev/null 2>&1
chk "throwaway database exists" "$(psql -U "${PGUSER:-postgres}" -tAc "select count(*) from t" "$PROJ")" "2"

head -c 32 /dev/urandom | base64 > "$W/key"; chmod 600 "$W/key"

# ── File mode ───────────────────────────────────────────────────────────────
echo "== File mode, for comparison =="
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/file" \
    --project-dir "$W/site" --name "$PROJ-file" > "$W/file/stdout" 2>"$W/file/stderr"; RC=$?
chk "file mode exits 0" "$RC" "0"
chk "file mode names its archive" "$(grep -o '^BACKUP_ARCHIVE=.*' "$W/file/stdout")" "BACKUP_ARCHIVE=$W/file/$PROJ-file.tar.gz.enc"
# Without --name the stamp is YYYYMMDD_HHMMSS — the one a management node's
# retention sorts a shelf by; a standalone project archive carrying any other
# shape sorted as the oldest thing on the shelf and was pruned first.
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/x" \
    --project-dir "$W/site" > "$W/x/stdout_default" 2>/dev/null
chk "the default archive name carries the YYYYMMDD_HHMMSS stamp" \
    "$(grep -o "^BACKUP_ARCHIVE=.*" "$W/x/stdout_default" | grep -cE "/$PROJ-[0-9]{8}_[0-9]{6}\.tar\.gz\.enc$")" "1"
rm -f "$W/x/$PROJ"-*.tar.gz.enc

# ── Stream mode, watched ────────────────────────────────────────────────────
echo "== Stream mode: no copy of the tree is staged =="
# A slow reader: take the first 4 KB — by then the dump is staged and tar is
# blocked on the un-drained pipe — look at the staging directory, then drain.
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" \
    --project-dir "$W/site" --name "$PROJ-stream" --archive - --report "$W/stream/report" 2>"$W/stream/stderr" | {
    head -c 4096 > "$W/stream/out.enc"
    sleep 0.5
    staging=$(ls -d "$W/stream"/.staging_* 2>/dev/null | head -1)
    if [ -n "$staging" ]; then
        ls -A "$staging/$PROJ-stream" > "$W/x/staged.list" 2>/dev/null
        [ -e "$W/stream/report" ] && echo early > "$W/x/timing" || echo notyet > "$W/x/timing"
    else
        echo "no staging dir" > "$W/x/staged.list"; echo unknown > "$W/x/timing"
    fi
    cat >> "$W/stream/out.enc"
}
RC=${PIPESTATUS[0]}
chk "stream mode exits 0" "$RC" "0"
chk "the report says TAR_RC=0 ENC_RC=0" "$(tr '\n' ' ' < "$W/stream/report")" "TAR_RC=0 ENC_RC=0 "
chk "no report while the stream was still flowing" "$(cat "$W/x/timing")" "notyet"
chk "the staging directory held the dump while the stream flowed" \
    "$(grep -c "^$PROJ-.*\.sql\.gz\.enc$" "$W/x/staged.list")" "1"
chk "and no project_files/ copy" "$(grep -c '^project_files$' "$W/x/staged.list")" "0"
chk "the staging directory is gone afterwards" "$(ls -d "$W/stream"/.staging_* 2>/dev/null | wc -l | tr -d ' ')" "0"
chk "no archive file was written" "$(ls "$W/stream"/*.tar.gz.enc 2>/dev/null | wc -l | tr -d ' ')" "0"
chk "stdout is an openssl envelope" "$(head -c 8 "$W/stream/out.enc")" "Salted__"
chk "every human line went to stderr" "$(grep -c 'Stream mode' "$W/stream/stderr")" "1"

# ── Same contents ───────────────────────────────────────────────────────────
echo "== The streamed archive matches the written one =="
mkdir -p "$W/x/file" "$W/x/stream"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/file/$PROJ-file.tar.gz.enc" 3< "$W/key" | tar -xz -C "$W/x/file"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/out.enc" 3< "$W/key" | tar -xz -C "$W/x/stream"; RC=$?
chk "the streamed archive extracts" "$RC" "0"
chk "one top-level directory, named for the archive" "$(ls "$W/x/stream")" "$PROJ-stream"
F="$W/x/file/$PROJ-file"; S="$W/x/stream/$PROJ-stream"
chk "project_files/ is under it" "$([ -d "$S/project_files" ] && echo yes || echo no)" "yes"
chk "the dump is at its root" "$(ls "$S"/*.sql.gz.enc 2>/dev/null | wc -l | tr -d ' ')" "1"
chk "shape.json is beside the dump" "$([ -f "$S/shape.json" ] && echo yes || echo no)" "yes"
chk "backup_info.txt is beside the dump" "$([ -f "$S/backup_info.txt" ] && echo yes || echo no)" "yes"
chk "project_files/ trees are identical" \
    "$(diff -r --no-dereference "$F/project_files" "$S/project_files" >/dev/null && echo same || echo differ)" "same"
chk "the big file survived byte for byte" "$(cmp -s "$W/site/public_html/sub/blob.bin" "$S/project_files/public_html/sub/blob.bin" && echo same || echo differ)" "same"
chk "a file symlink keeps its target" "$(readlink "$S/project_files/link_to_index")" "public_html/index.php"
chk "a hard link extracts, its target renamed with the member it points at" "$(cmp -s "$S/project_files/public_html/index.php" "$S/project_files/public_html/index_hardlink.php" && [ "$(stat -c %h "$S/project_files/public_html/index_hardlink.php")" = "2" ] && echo linked || echo broken)" "linked"
chk "a directory symlink keeps its ./ target untouched by the rename" "$(readlink "$S/project_files/link_to_dir")" "./public_html"
chk "vendor/ is in neither archive" "$([ -e "$F/project_files/vendor" ] || [ -e "$S/project_files/vendor" ] && echo present || echo absent)" "absent"
chk "backups/ (earlier archives) is in neither archive" "$([ -e "$F/project_files/backups" ] || [ -e "$S/project_files/backups" ] && echo present || echo absent)" "absent"
chk "no stray ./ member and nothing outside the top directory" "$(openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/out.enc" 3< "$W/key" | tar -tz | grep -v "^$PROJ-stream/" | wc -l | tr -d ' ')" "0"

fd=$(ls "$F"/*.sql.gz.enc); sd=$(ls "$S"/*.sql.gz.enc)
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$fd" 3< "$W/key" | gunzip > "$W/x/file.sql"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$sd" 3< "$W/key" | gunzip > "$W/x/stream.sql"
# pg_dump salts each dump with a one-off \restrict token; everything else is the data.
chk "the dumps decrypt to the same SQL" "$(diff <(grep -v '^\\\(un\)\?restrict ' "$W/x/file.sql") <(grep -v '^\\\(un\)\?restrict ' "$W/x/stream.sql") >/dev/null && echo same || echo differ)" "same"
chk "and the SQL carries the rows" "$(grep -c "^1	one$" "$W/x/stream.sql")" "1"

# ── The instructions inside the archive run as they are written ─────────────
echo "== backup_info.txt's own steps open the archive =="
INFO="$F/backup_info.txt"
chk "step 1 gives open the archive its tamper tag is checked against" \
    "$(grep -cF -- "open --sidecar $PROJ-file.tar.gz.enc.keys.json --archive $PROJ-file.tar.gz.enc --private" "$INFO")" "1"
# The written lines, with only the key's place changed and the output kept in a file.
mkdir -p "$W/x/hand"
sed -n 's,^ *\(openssl enc .*| tar -xz\)$,\1,p' "$INFO" | sed "s,/tmp/k,$W/key,g" > "$W/x/hand/extract.sh"
cp "$W/file/$PROJ-file.tar.gz.enc" "$W/x/hand/"
( cd "$W/x/hand" && bash extract.sh </dev/null >/dev/null 2>&1 ); RC=$?
chk "the extract line works with no prompt" "$RC" "0"
# The database line, with this tree's own copy of the tool it names (the scratch site has none),
# the sign-in this gate has, and no question asked. A row changed first proves it loaded.
restore_line() {   # INFO OUT
    sed -n 's,^ *\(bash project_files/maintenance_scripts/sysadmin_tools/restore_database.sh .*\)$,\1,p' "$1" \
        | sed "s,project_files/maintenance_scripts,$ROOT/maintenance_scripts,; s,/tmp/k,$W/key,; s,\$, --non-interactive --db-user ${PGUSER:-postgres}," > "$2"
}
rows_of() { psql -U "${PGUSER:-postgres}" -d "$PROJ" -tAc "SELECT string_agg(name, ',' ORDER BY id) FROM t" 2>/dev/null; }
restore_line "$INFO" "$W/x/hand/dump.sh"
psql -U "${PGUSER:-postgres}" -d "$PROJ" -c "UPDATE t SET name = 'changed'" >/dev/null 2>&1
( cd "$W/x/hand/$PROJ-file" && bash ../dump.sh </dev/null > ../hand.out 2>&1 ); RC=$?
chk "the database line works with no prompt" "$RC|$(grep -c '^RESTORE_OK' "$W/x/hand/hand.out")" "0|1"
chk "and brings the rows back" "$(rows_of)" "one,two"

mkdir -p "$W/plain"
bash "$BACKUP" "$PROJ" --non-interactive --plaintext --output-dir "$W/plain" --project-dir "$W/site" --name "$PROJ-plain" >/dev/null 2>&1
tar -xzf "$W/plain/$PROJ-plain.tar.gz" -C "$W/plain" 2>/dev/null
restore_line "$W/plain/$PROJ-plain/backup_info.txt" "$W/plain/dump.sh"
psql -U "${PGUSER:-postgres}" -d "$PROJ" -c "UPDATE t SET name = 'changed'" >/dev/null 2>&1
( cd "$W/plain/$PROJ-plain" && bash ../dump.sh </dev/null > ../hand.out 2>&1 ); RC=$?
chk "a plaintext backup's database line brings the rows back" "$RC|$(rows_of)" "0|one,two"

# ── restore_project.sh accepts it ───────────────────────────────────────────
echo "== restore_project.sh reads the streamed archive =="
cp "$W/stream/out.enc" "$W/x/$PROJ-stream.tar.gz.enc"
OUT=$(bash "$RESTORE" "$PROJ" "$W/x/$PROJ-stream.tar.gz.enc" --dry-run --with-code --key-file "$W/key" 2>&1); RC=$?
chk "--dry-run verification passes" "$RC" "0"
chk "it found the database backup" "$(echo "$OUT" | grep -c 'Database backup found')" "1"
chk "it found the project files" "$(echo "$OUT" | grep -c 'Project files found')" "1"
chk "it read the shape" "$(echo "$OUT" | grep -c 'Shape recorded')" "1"

# ── Argument contract ───────────────────────────────────────────────────────
echo "== Argument contract =="
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" --archive - >/dev/null 2>"$W/x/noreport"; RC=$?
chk "--archive - without --report is refused" "$RC" "1"
chk "and says why" "$(grep -c 'requires --report' "$W/x/noreport")" "1"

# ── --exclude-from: the offloaded files' local paths ────────────────────────
echo "== --exclude-from leaves out exactly the listed paths =="
mkdir -p "$W/site/static_files/uploads/avatar" "$W/site/uploads" "$W/x/ex"
echo "cloud blob"    > "$W/site/static_files/uploads/photo_x1.jpg"
echo "its variant"   > "$W/site/static_files/uploads/avatar/photo_x1.jpg"
echo "not offloaded" > "$W/site/static_files/uploads/kept_y2.jpg"
echo "restricted"    > "$W/site/uploads/photo_x1.jpg"
echo "same name, unlisted path" > "$W/site/public_html/photo_x1.jpg"
printf '%s\n' static_files/uploads/photo_x1.jpg static_files/uploads/avatar/photo_x1.jpg uploads/photo_x1.jpg > "$W/x/exclude"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" \
    --name "$PROJ-ex" --archive - --report "$W/stream/report_ex" --exclude-from "$W/x/exclude" > "$W/stream/ex.enc" 2>"$W/stream/ex.err"; RC=$?
chk "stream mode with --exclude-from exits 0" "$RC" "0"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/ex.enc" 3< "$W/key" | tar -tz > "$W/x/ex.list"
P="$PROJ-ex/project_files"
chk "the listed original is left out" "$(grep -c "^$P/static_files/uploads/photo_x1.jpg$" "$W/x/ex.list")" "0"
chk "the listed variant is left out" "$(grep -c "^$P/static_files/uploads/avatar/photo_x1.jpg$" "$W/x/ex.list")" "0"
chk "the listed restricted path is left out" "$(grep -c "^$P/uploads/photo_x1.jpg$" "$W/x/ex.list")" "0"
chk "an unlisted file beside them stays" "$(grep -c "^$P/static_files/uploads/kept_y2.jpg$" "$W/x/ex.list")" "1"
chk "a same-named file at an unlisted path stays" "$(grep -c "^$P/public_html/photo_x1.jpg$" "$W/x/ex.list")" "1"
chk "the uploads directories themselves are still archived" "$(grep -c "^$P/static_files/uploads/avatar/$" "$W/x/ex.list")" "1"

# ── --exclude NAME: the site's backup_exclude names, at any depth ───────────
echo "== --exclude leaves out a name at any depth, in both modes =="
mkdir -p "$W/site/public_html/deep/sync" "$W/site/sync"
echo "release tarball" > "$W/site/public_html/joinery-core-1.2.tar.gz"
echo "a sync tree"     > "$W/site/sync/a.txt"
echo "a nested one"    > "$W/site/public_html/deep/sync/b.txt"
echo "kept"            > "$W/site/public_html/deep/kept.txt"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" \
    --name "$PROJ-exn" --archive - --report "$W/stream/report_exn" --exclude sync --exclude 'joinery-core-*.tar.gz' \
    > "$W/stream/exn.enc" 2>/dev/null; RC=$?
chk "stream mode with --exclude exits 0" "$RC" "0"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/exn.enc" 3< "$W/key" | tar -tz > "$W/x/exn.list"
P="$PROJ-exn/project_files"
chk "a matching file is left out" "$(grep -c "joinery-core-1.2.tar.gz$" "$W/x/exn.list")" "0"
chk "a matching directory at the root is left out" "$(grep -c "^$P/sync/" "$W/x/exn.list")" "0"
chk "a matching directory deeper down is left out" "$(grep -c "^$P/public_html/deep/sync/" "$W/x/exn.list")" "0"
chk "its neighbour stays" "$(grep -c "^$P/public_html/deep/kept.txt$" "$W/x/exn.list")" "1"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/x" --project-dir "$W/site" \
    --name "$PROJ-exn-file" --exclude sync --exclude 'joinery-core-*.tar.gz' > /dev/null 2>&1; RC=$?
chk "file mode with --exclude exits 0" "$RC" "0"
openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/x/$PROJ-exn-file.tar.gz.enc" 3< "$W/key" | tar -tz > "$W/x/exn_file.list"
chk "file mode leaves out the same" "$(grep -cE 'joinery-core-1.2.tar.gz$|/sync/' "$W/x/exn_file.list")" "0"
chk "file mode keeps the neighbour" "$(grep -c '/public_html/deep/kept.txt$' "$W/x/exn_file.list")" "1"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/x" --project-dir "$W/site" \
    --exclude 'a/b' > /dev/null 2>&1; RC=$?
chk "a name with a slash is refused" "$RC" "1"
rm -rf "$W/site/sync" "$W/site/public_html/deep" "$W/site/public_html/joinery-core-1.2.tar.gz" "$W/x/$PROJ-exn-file.tar.gz.enc"

# ── A site's archive holds its database, or there is no archive ─────────────
echo "== A site whose database cannot be read is not backed up =="
site_backup() { bash "$BACKUP" "$1" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" \
    --name "$PROJ-nodb" --archive - --report "$W/stream/report_nodb" > "$W/stream/nodb.enc" 2>"$W/x/nodb.err"; }
members() { openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/nodb.enc" 3< "$W/key" 2>/dev/null | tar -tz 2>/dev/null; }
(export PGUSER=joinery_nobody_$$ PGPASSWORD=wrong; site_backup "$PROJ"); RC=$?
chk "PostgreSQL refuses the sign-in: the run fails" "$RC" "1"
chk "it says so, and writes neither archive nor report" \
    "$(grep -c "did not say whether database '$PROJ' exists" "$W/x/nodb.err")|$(wc -c < "$W/stream/nodb.enc")|$([ -e "$W/stream/report_nodb" ] && echo report || echo none)" "1|0|none"
cp "$W/site/config/Globalvars_site.php" "$W/x/config.keep"
sed -i "s/'$PROJ'/'${PROJ}_gone'/" "$W/site/config/Globalvars_site.php"
site_backup "$PROJ"; RC=$?
chk "the database its config names is not there: the run fails and names it" "$RC|$(grep -c "Database '${PROJ}_gone', which .* names, does not exist" "$W/x/nodb.err")" "1|1"
cp "$W/x/config.keep" "$W/site/config/Globalvars_site.php"
mkdir -p "$W/noisy"; printf '#!/bin/sh\necho "WARNING:  database \\"postgres\\" has a collation version mismatch" >&2\nexec %s "$@"\n' "$(command -v psql)" > "$W/noisy/psql"; chmod 755 "$W/noisy/psql"
(export PATH="$W/noisy:$PATH"; site_backup "$PROJ"); RC=$?
chk "a warning PostgreSQL prints on connecting is no answer: the database is found" "$RC|$(members | grep -c "/$PROJ-[0-9_]*\.sql\.gz\.enc$")" "0|1"
site_backup "${PROJ}_folder"; RC=$?
chk "a site whose folder has another name than its database: the config's is taken" "$RC|$(members | grep -c "/$PROJ-[0-9_]*\.sql\.gz\.enc$")" "0|1"
# No config and so no site: only a virtualhost names it, as 000-default does here.
if [ -f /etc/apache2/sites-available/000-default.conf ]; then
    mv "$W/site/config/Globalvars_site.php" "$W/x/config.keep"
    site_backup 000-default; RC=$?
    chk "a project with no config and no database is archived without one" "$RC|$(members | grep -c "/NO_DATABASE.txt$")" "0|1"
    # With no pair handed in, postgres by peer: refused here, and said, never a silent end.
    [ "$(id -u)" -eq 0 ] || { (unset PGUSER PGPASSWORD; site_backup 000-default); RC=$?
    chk "nor does it end without a reason when no pair is handed in" "$RC|$([ "$RC" = 0 ] || grep -c "did not say whether database '000-default' exists" "$W/x/nodb.err")" "$([ "$RC" = 0 ] && echo '0|' || echo '1|1')"; }
    mv "$W/x/config.keep" "$W/site/config/Globalvars_site.php"
else
    echo "  SKIP: no 000-default virtualhost here to stand for a project with no config"
fi

# ── Root-only config/ files: left out by name, said out loud ────────────────
# A run that cannot read config/admin_credentials.txt (600 root:root on every
# node) leaves it out and says so; any other unreadable file still fails the
# run. Only meaningful for an account that is not root and has no sudo, which
# is the web user's own backup.
if [ "$(id -u)" -ne 0 ] && ! grep -Eq 'NOPASSWD:([[:space:]]*[A-Z]+:)*[[:space:]]*ALL([[:space:]]|$)' < <(sudo -n -l 2>/dev/null); then
    echo "== A root-only config/ file is left out; any other unreadable file fails the run =="
    echo "first-login password" > "$W/site/config/admin_credentials.txt"; chmod 000 "$W/site/config/admin_credentials.txt"
    bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" \
        --name "$PROJ-ro" --archive - --report "$W/stream/report_ro" > "$W/stream/ro.enc" 2>"$W/stream/ro.err"; RC=$?
    chk "stream mode exits 0 with a root-only file it cannot read" "$RC" "0"
    chk "the report says tar 0" "$(grep -c '^TAR_RC=0$' "$W/stream/report_ro")" "1"
    chk "no warning is printed for it" "$(grep -c 'root-only' "$W/stream/ro.err")" "0"
    openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in "$W/stream/ro.enc" 3< "$W/key" | tar -tz > "$W/x/ro.list"
    chk "the file is not in the archive" "$(grep -c "/config/admin_credentials.txt$" "$W/x/ro.list")" "0"
    chk "the rest of config/ is" "$(grep -c "/config/Globalvars_site.php$" "$W/x/ro.list")" "1"
    bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/x" --project-dir "$W/site" \
        --name "$PROJ-ro-file" > /dev/null 2>"$W/x/ro_file.err"; RC=$?
    chk "file mode leaves it out too" "$RC" "0"

    echo "someone's token" > "$W/site/config/some_token"; chmod 000 "$W/site/config/some_token"
    bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/stream" --project-dir "$W/site" \
        --name "$PROJ-ro2" --archive - --report "$W/stream/report_ro2" > /dev/null 2>"$W/stream/ro2.err"
    chk "an unreadable file not on the list still fails the run" "$(grep -c '^TAR_RC=2$' "$W/stream/report_ro2")" "1"
    chmod 600 "$W/site/config/admin_credentials.txt" "$W/site/config/some_token"
fi

echo "== an output directory inside the site =="
mkdir -p "$W/site/public_html/out" "$W/site/backups"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/site/public_html/out" --project-dir "$W/site" \
    --name "$PROJ-inside" > "$W/x/inside.err" 2>&1; RC=$?
chk "inside the site: refused, naming the folder to use" "$RC|$(grep -c 'backups/ folder' "$W/x/inside.err")" "1|1"
chk "and nothing is left in it" "$(ls -A "$W/site/public_html/out" | wc -l)" "0"
ln -s "$W/site/public_html/out" "$W/x/outlink"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/x/outlink" --project-dir "$W/site" \
    --name "$PROJ-link" > /dev/null 2>&1; RC=$?
chk "reached through a link: refused too" "$RC" "1"
bash "$BACKUP" "$PROJ" --non-interactive --key-file "$W/key" --output-dir "$W/site/backups" --project-dir "$W/site" \
    --name "$PROJ-own" > /dev/null 2>&1; RC=$?
chk "its own backups/ folder, which no backup takes: allowed" "$RC|$([ -s "$W/site/backups/$PROJ-own.tar.gz.enc" ] && echo made)" "0|made"

echo
echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"
[ $failed -eq 0 ]
