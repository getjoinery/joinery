#!/bin/bash
# @joinery-test
# name: backup_verify_standalone
# tier: db
# slow: true
# env: dev-only
# needs: []
# timeout: 300
# covers: [public_html/tests/lib/scratch_databases.sh, maintenance_scripts/sysadmin_tools/backup_project.sh, maintenance_scripts/sysadmin_tools/backup_database.sh, maintenance_scripts/sysadmin_tools/restore_database.sh, maintenance_scripts/sysadmin_tools/_backup_root_only_files.sh, maintenance_scripts/sysadmin_tools/_dump_without_owners.sh, maintenance_scripts/sysadmin_tools/host_runner_lock.sh, maintenance_scripts/sysadmin_tools/reconcile_site.sh, maintenance_scripts/install_tools/_pg_admin.sh, maintenance_scripts/install_tools/_config_value.php, maintenance_scripts/install_tools/_restore_guard.sh, maintenance_scripts/install_tools/_host_restrictions.sh, public_html/includes/BackupVerifier.php, public_html/includes/BackupStaging.php, public_html/includes/BackupNaming.php, public_html/includes/BackupEnvelope.php, public_html/includes/BackupObjects.php, public_html/includes/BackupFetch.php, public_html/includes/BackupChain.php, public_html/includes/SealedBox.php, public_html/includes/XWing.php, public_html/includes/MlKem768.php, public_html/includes/BackupRecoveryKey.php, public_html/includes/Globalvars.php]
#
# Verifying a standalone backup, one archive that needs no other, with real tar,
# real openssl and a real PostgreSQL (specs/standalone_backup_verification.md
# WP2). The archive is made by backup_project.sh, the script a run makes it
# with, and the engine (includes/BackupVerifier.php) is called directly: the
# fetching path takes only https links, and has backup_standalone_staging.
#
# A pass lets retention delete older backups, so most of this is about what
# must NOT pass:
#
#   * level 2 passes the real archive and counts the site's files; level 3
#     brings back exactly the fixture's files and rows; neither leaves anything
#   * a changed byte, a changed or missing key file, and an archive with a right
#     tag that would not bring the site back (no dump, two, a short one, no site
#     files ...) each fail with the reason
#   * names inside an archive are only names, whatever is in them
#   * every stage of every pipe failing alone fails the verify, and is named
#   * too little disk for the dump is a skip with both numbers

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/sysadmin_tools"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}
kv() { printf '%s\n' "$1" | sed -n "s/^$2=//p" | head -1; }

# Database password the way the engines resolve it.
# The site's own pair: a site on its own database role (site_db_role.sh) runs
# this gate as that role, which has CREATEDB and owns what it makes; a config
# still on postgres runs it as postgres. PGUSER goes to every -U below.
if [ -z "${PGPASSWORD:-}" ]; then
    CFG="$ROOT/config/Globalvars_site.php"
    if [ -f "$CFG" ]; then
        PGPASSWORD="$(php "$ROOT/maintenance_scripts/install_tools/_config_value.php" "$CFG" dbpassword 2>/dev/null)"
        PGUSER="$(php "$ROOT/maintenance_scripts/install_tools/_config_value.php" "$CFG" dbusername 2>/dev/null)"
        export PGPASSWORD
        [ -n "$PGUSER" ] && export PGUSER
            # psql with no -d opens the database named after the user; the role has none.
    [ -n "$PGUSER" ] && export PGDATABASE=postgres
    fi
fi
if ! psql -U "${PGUSER:-postgres}" -c "SELECT 1;" >/dev/null 2>&1; then
    echo "  SKIP: no postgres connection available"
    echo "RESULT: PASS 0 0"
    exit 0
fi

W=$(mktemp -d /tmp/jy_verify_standalone_XXXXXX)
# What a killed run of this gate left behind.
# shellcheck source=/dev/null
. "$ROOT/public_html/tests/lib/scratch_databases.sh"
reclaim_scratch_databases jt_vsa_src

SRC="jt_vsa_src_$$"
cleanup() {
    dropdb -U "${PGUSER:-postgres}" --if-exists "$SRC" >/dev/null 2>&1
    rm -rf "${W:?}"
}
trap cleanup EXIT

# ── The fixture: a real archive ─────────────────────────────────────────────
echo "== A standalone archive, made by backup_project.sh =="
dropdb -U "${PGUSER:-postgres}" --if-exists "$SRC" >/dev/null 2>&1
createdb -U "${PGUSER:-postgres}" "$SRC"
psql -U "${PGUSER:-postgres}" -d "$SRC" -q -c \
    "CREATE TABLE t(id int primary key, v text); INSERT INTO t SELECT g, 'row' || g || repeat('x', 400) FROM generate_series(1,500) g;"
# Named for this run: another run of this gate may be using the same server.
STAMP=20261214_044520; PROJ="jtproj$$"; NAME="$PROJ-$STAMP"; ARCH="$NAME.tar.gz.enc"
mkdir -p "$W/site/public_html/sub" "$W/site/config" "$W/site/static_files" "$W/good" "$W/tmp" "$W/x"
cat > "$W/site/config/Globalvars_site.php" <<PHP
<?php
\$this->settings['deployment_environment'] = 'docker';
\$this->settings['dbusername'] = 'postgres';
\$this->settings['dbname'] = '$SRC';
PHP
echo '<?php echo "hi";' > "$W/site/public_html/index.php"
head -c 400000 /dev/urandom > "$W/site/public_html/sub/blob.bin"
echo "a name with spaces" > "$W/site/static_files/a b.txt"
SITE_FILES=$(find "$W/site" -type f | wc -l); SITE_BYTES=$(find "$W/site" -type f -printf '%s\n' | awk '{n+=$1} END{print n}')
printf 'tagged.%s' "$(head -c 32 /dev/urandom | base64 -w0)" > "$W/key"; chmod 600 "$W/key"
bash "$TOOLS/backup_project.sh" "$PROJ" --project-dir "$W/site" --name "$NAME" --key-file "$W/key" --non-interactive \
    --output-dir "$W/x" --archive - --report "$W/x/report" > "$W/good/$ARCH" 2>"$W/x/stderr"; RC=$?
chk "backup_project.sh made the archive" "$RC" "0"

# The engine: LEVEL ARCHIVE_PATH KEY_FILE [free bytes, as seen once the archive
# is unpacked]. An s before the level first writes the key file a run writes
# beside an archive; an s alone does only that.
cat > "$W/engine.php" <<'PHP'
<?php
list(, $public_html, $what, $a, $b) = $argv;
require_once $public_html . '/includes/PathHelper.php';
if ($what[0] === 's') {
	$key = file_get_contents($b);
	$pub = (new XWing())->publicKey(random_bytes(XWing::SEED_BYTES));
	$envelope = BackupEnvelope::build($key, basename($a), array(array('kind' => 'recovery', 'pub' => $pub)));
	BackupEnvelope::write_sidecar(BackupEnvelope::sidecar_name($a), BackupEnvelope::with_archive_tag($envelope, $key,
		array('name' => basename($a), 'bytes' => filesize($a), 'sha256' => hash_file('sha256', $a))));
	$what = substr($what, 1);
	if ($what === '') { exit(0); }
}
if (isset($argv[5])) {
	$left = array(PHP_INT_MAX, (int)$argv[5]);
	BackupVerifier::$free_for_tests = function () use (&$left) { return count($left) > 1 ? array_shift($left) : $left[0]; };
}
$settings = Globalvars::get_instance();
$r = ($what === '3')
	? BackupVerifier::rehearse_standalone(dirname($a), basename($a), $b, array(
		'user' => (string)$settings->get_setting('dbusername', true, true), 'password' => (string)$settings->get_setting('dbpassword', true, true),
		'connect_db' => (string)$settings->get_setting('dbname', true, true), 'host' => 'localhost', 'port' => 5432))
	: BackupVerifier::read_standalone(dirname($a), basename($a), $b);
echo BackupVerifier::format_contract($r) . 'RESTORED=' . (int)($r['restored_bytes'] ?? 0) . "\nWORDS=" . BackupVerifier::describe($r) . "\n";
PHP
engine() { TMPDIR="$W/tmp" php "$W/engine.php" "$ROOT/public_html" "$1" "$2" "${3:-$W/key}" ${4:+"$4"} 2>"$W/x/engine.err"; }
encrypt() { openssl enc -aes-256-cbc -salt -pbkdf2 -pass "file:${1:-$W/key}"; }
decrypt() { openssl enc -d -aes-256-cbc -pbkdf2 -pass "file:$W/key"; }
fails() { # WHAT DIR WORDS [LEVEL]: the archive in DIR fails at level 2 and the reason holds WORDS.
    OUT=$(engine "${4:-2}" "$W/$2/$ARCH")
    chk "$1 fails" "$(kv "$OUT" VERIFY_RESULT)" "fail"
    chk "  and says so" "$(kv "$OUT" VERIFY_REASON | grep -cF -- "$3")" "1"
}
engine s "$W/good/$ARCH"
GOOD="$ARCH $ARCH.keys.json "

echo "== Level 2: opened and read =="
OUT=$(engine 2 "$W/good/$ARCH")
chk "it passes level 2" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON)" "pass "
chk "at level 2" "$(kv "$OUT" VERIFY_LEVEL)" "2"
chk "named by its archive" "$(kv "$OUT" VERIFY_RUN)" "$ARCH"
chk "with the time its name carries" "$(kv "$OUT" VERIFY_RUN_TIME)" "2026-12-14 04:45:20"
chk "one archive read" "$(kv "$OUT" VERIFY_ARTIFACTS)" "1"
chk "all its bytes" "$(kv "$OUT" VERIFY_BYTES)" "$(stat -c %s "$W/good/$ARCH")"
chk "and the site's own files counted, not the archive's others" "$(kv "$OUT" VERIFY_FILES)" "$SITE_FILES"
chk "nothing is left beside it or in the temp folder" "$(ls "$W/good" | tr '\n' ' ')$(ls -A "$W/tmp" | wc -l)" "${GOOD}0"

echo "== Level 3: rehearsed =="
leftover_dbs() { psql -U "${PGUSER:-postgres}" -XtAc "SELECT count(*) FROM pg_database WHERE datname LIKE 'verify\\_$PROJ\\_%'"; }
# The dump's size is known only once it is out of the archive, so the disk is
# looked at again then. This run is told of exactly the room the load needs.
DUMP_BYTES=$(decrypt < "$W/good/$ARCH" | tar -xzO --wildcards "$NAME/*.sql.gz.enc" | wc -c)
OUT=$(engine 3 "$W/good/$ARCH" "$W/key" $((DUMP_BYTES * 3)))
chk "it passes level 3, with exactly enough room" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON)" "pass "
chk "with exactly the fixture's files" "$(kv "$OUT" VERIFY_FILES)" "$SITE_FILES"
chk "and their bytes" "$(kv "$OUT" RESTORED)" "$SITE_BYTES"
chk "and the fixture's rows" "$(kv "$OUT" VERIFY_ROWS)" "t:500"
chk "nothing is left beside it or in the temp folder after that either" "$(ls "$W/good" | tr '\n' ' ')$(ls -A "$W/tmp" | wc -l)" "${GOOD}0"
chk "and the throwaway database is gone" "$(leftover_dbs)" "0"

# Too little is a skip with both numbers, never a failure.
OUT=$(engine 3 "$W/good/$ARCH" "$W/key" $((DUMP_BYTES * 3 - 1)))
chk "no room to load the dump is a skip" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON)" "skipped disk"
chk "that says what it needs and what is free" "$(kv "$OUT" VERIFY_NEEDS_BYTES) $(kv "$OUT" VERIFY_FREE_BYTES)" "$((DUMP_BYTES * 3)) $((DUMP_BYTES * 3 - 1))"
chk "and leaves nothing behind" "$(ls "$W/good" | tr '\n' ' ')$(ls -A "$W/tmp" | wc -l) $(leftover_dbs)" "${GOOD}0 0"

echo "== A standalone archive under another name =="
OTHER="other-20270101_000000.tar.gz.enc"
mkdir "$W/renamed"; cp "$W/good/$ARCH" "$W/renamed/$OTHER"; cp "$W/good/$ARCH.keys.json" "$W/renamed/$OTHER.keys.json"
OUT=$(engine 2 "$W/renamed/$OTHER")
chk "is still that backup" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON) $(kv "$OUT" VERIFY_FILES)" "pass  $SITE_FILES"

echo "== A standalone archive that is not what its run wrote =="
mkdir "$W/flipped"; cp "$W/good/"* "$W/flipped/"
printf '\x00\x01' | dd of="$W/flipped/$ARCH" bs=1 seek=100000 count=2 conv=notrunc 2>/dev/null
fails "one changed byte" flipped "$ARCH is not the archive its tamper tag names"
OUT=$(engine 3 "$W/flipped/$ARCH")
chk "and at level 3" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_LEVEL)" "fail 3"
mkdir "$W/retagged"; cp "$W/good/$ARCH" "$W/retagged/"; sed 's/"bytes": \([0-9]*\)/"bytes": 1\1/' "$W/good/$ARCH.keys.json" > "$W/retagged/$ARCH.keys.json"
fails "a changed key file" retagged "tamper tag does not match its envelope"
mkdir "$W/keyless"; cp "$W/good/$ARCH" "$W/keyless/"
fails "an archive with no key file" keyless "Could not read the backup envelope"

# The good archive's folder, unpacked, to make others from.
decrypt < "$W/good/$ARCH" | tar -xzf - -C "$W/x"
DUMPNAME=$(basename "$(ls "$W/x/$NAME"/*.sql.gz.enc)")
decrypt < "$W/x/$NAME/$DUMPNAME" > "$W/x/dump.sql.gz"
repack() { # DIR [keep]: a fresh copy of that folder at $T, without its dump unless told to keep it.
    rm -rf "${W:?}/tree"; mkdir -p "$W/tree" "$W/$1"; cp -r "$W/x/$NAME" "$W/tree/"; T="$W/tree/$NAME"
    [ "${2:-}" = keep ] || rm -f "${T:?}/${DUMPNAME:?}"
}
pack() { # DIR [KEY_FILE]: what is at $W/tree now, as an archive in DIR.
    ( cd "$W/tree" && tar -cz --no-unquote -- * ) | encrypt "${2:-$W/key}" > "$W/$1/$ARCH"
}
unfit() { # WHAT DIR WORDS: that archive, given a right tag, still fails, and the reason holds WORDS.
    pack "$2"; fails "$1" "$2" "$3" s2
}

# A key from before tamper tags owes none, and the archive still has to open.
head -c 32 /dev/urandom | base64 > "$W/oldkey"
repack untagged; encrypt "$W/oldkey" < "$W/x/dump.sql.gz" > "$T/$DUMPNAME"; pack untagged "$W/oldkey"
OUT=$(engine s2 "$W/untagged/$ARCH" "$W/oldkey")
chk "an archive from before tamper tags passes" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON)" "pass "
printf '\x00\x01' | dd of="$W/untagged/$ARCH" bs=1 seek=100000 count=2 conv=notrunc 2>/dev/null
OUT=$(engine 2 "$W/untagged/$ARCH" "$W/oldkey")
chk "and with a changed byte it does not" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON | grep -c 'listing it failed')" "fail 1"

# Each of these is a sound archive with a right tag; only what it holds is wrong.
echo "== A standalone archive that would not bring the site back =="
repack nodump; echo "no database" > "$T/NO_DATABASE.txt"
unfit "one with NO_DATABASE.txt in place of its dump" nodump "holds no database dump, so it cannot bring the site back (its NO_DATABASE.txt says"
repack bare; mkdir "$T/project_files/db"; cp "$W/x/dump.sql.gz" "$T/project_files/db/old.sql.gz"
unfit "one whose only dump is a file of the site" bare "holds no database dump"
repack two keep; cp "$T/$DUMPNAME" "$T/another.sql.gz.enc"
unfit "one with two dumps" two "holds 2 database dumps"
repack plain; cp "$W/x/dump.sql.gz" "$T/plain.sql.gz"
unfit "one whose dump is not encrypted" plain "holds a database dump that is not encrypted"
repack nosite keep; rm -rf "${T:?}/project_files"
unfit "one with no site files" nosite "holds no site files"
repack tops keep; mkdir "$W/tree/second"; echo x > "$W/tree/second/f"
unfit "one with two top folders" tops "is not laid out as a backup of a site"
repack folder; mkdir "$T/$DUMPNAME"
unfit "one with a folder where the dump goes" folder "holds no database dump"
repack linked; ln -s project_files/public_html/index.php "$T/$DUMPNAME"
unfit "one with a link where the dump goes" linked "the database dump inside it could not be read to its end"
repack words; echo "SELECT 1;" | gzip | encrypt > "$T/$DUMPNAME"
unfit "one whose dump is not one PostgreSQL wrote" words "does not look like a PostgreSQL dump"
repack otherkey; encrypt "$W/oldkey" < "$W/x/dump.sql.gz" > "$T/$DUMPNAME"
unfit "one whose dump another key encrypted" otherkey "decrypting the dump failed"

# The outer archive is whole and lists to its end; only the dump in it is short.
repack cut; head -c $((DUMP_BYTES / 2)) "$W/x/$NAME/$DUMPNAME" > "$T/$DUMPNAME"
unfit "one whose dump was cut short" cut "the database dump inside it could not be read to its end (decrypting the dump failed"
repack cutgz; head -c $(($(stat -c %s "$W/x/dump.sql.gz") / 2)) "$W/x/dump.sql.gz" | encrypt > "$T/$DUMPNAME"
unfit "one whose dump was cut short before it was encrypted" cutgz "(decompressing the dump failed (exit 1): gzip: stdin: unexpected end of file)"
# Every layer is whole and psql would load it without a complaint: half the rows are not there.
gunzip -c "$W/x/dump.sql.gz" > "$W/x/dump.sql"; head -c $(($(stat -c %s "$W/x/dump.sql") / 2)) "$W/x/dump.sql" | gzip | encrypt > "$W/x/half.sql.gz.enc"
repack half; cp "$W/x/half.sql.gz.enc" "$T/$DUMPNAME"
unfit "one whose dump stops half way, compressed and sealed whole" half "the database dump inside it stops before the line a PostgreSQL dump ends with"

echo "== Names in an archive are only names =="
# A top folder and a dump named to be read as an option, a pattern, an escape,
# a command, two lines, and bytes that are no text at all.
ODD=$'--to-command=touch *[a]?"\'$(touch pwned)\\n\n\tx\xff\xc3\xa9'
repack odd keep; mv -- "$T/$DUMPNAME" "$T/$ODD.sql.gz.enc"; mv -- "$T" "$W/tree/$ODD"; pack odd
OUT=$(cd "$W/tmp" && engine s2 "$W/odd/$ARCH")
chk "an archive with such names passes level 2" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON) $(kv "$OUT" VERIFY_FILES)" "pass  $SITE_FILES"
# With no room for the load, so the answer says the dump came out whole and
# the load, which the levels above have shown, is not done again.
OUT=$(cd "$W/tmp" && engine 3 "$W/odd/$ARCH" "$W/key" 0)
chk "and its dump comes out of it at level 3" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON) $(kv "$OUT" VERIFY_NEEDS_BYTES)" "skipped disk $((DUMP_BYTES * 3))"
chk "and none of them did anything" "$(ls -A "$W/tmp" | wc -l) $(ls "$W/odd" | tr '\n' ' ')" "0 $GOOD"
repack climb keep
( cd "$W/tree" && tar -cz -P --transform 's,/project_files/config,/../../climbed,' -- * ) | encrypt > "$W/climb/$ARCH"
OUT=$(engine s3 "$W/climb/$ARCH")
chk "an archive whose files climb out of its folder does not unpack" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON | grep -c 'unpacking it failed')" "fail 1"
chk "and puts nothing outside it" "$(find "$W" -name 'climbed*' | wc -l) $(ls "$W/climb" | tr '\n' ' ')" "0 $GOOD"

# A program that does its work and then says it failed: nothing after it sees
# anything wrong, so only its own exit status can tell. Each must fail the
# verify and be the one stage that is named.
echo "== Each stage of each pipe, failing alone =="
stage_fails() { # TOOL ARGUMENT NTH LEVEL WHAT: the NTH call of TOOL with ARGUMENT in its command answers 9.
    rm -rf "${W:?}/bin"; mkdir "$W/bin"
    cat > "$W/bin/$1" <<SH
#!/bin/bash
"$(command -v "$1")" "\$@"; rc=\$?
if [[ " \$* " == *"$2"* ]]; then
    echo x >> "$W/bin/calls"
    [ "\$(wc -l < "$W/bin/calls")" -eq $3 ] && exit 9
fi
exit \$rc
SH
    chmod +x "$W/bin/$1"
    OUT=$(PATH="$W/bin:$PATH" engine "$4" "$W/good/$ARCH")
    chk "$5" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON | grep -oE '[a-z][a-z ]* failed \(exit [0-9]+\)' | tr '\n' ';')" "fail $5 failed (exit 9);"
}
stage_fails openssl "-pass fd:3"  1 2 "decrypting it"
stage_fails tar     "-tz"         1 2 "listing it"
stage_fails awk     "DUMPS"       1 2 "counting what it holds"
stage_fails openssl "-pass fd:3"  2 2 "decrypting the archive"
stage_fails tar     "-xzO"        1 2 "taking the dump out of it"
stage_fails openssl "-pass fd:4"  1 2 "decrypting the dump"
stage_fails gunzip  "-c"          1 2 "decompressing the dump"
stage_fails head    "-c"          1 2 "reading the dump to its end"
stage_fails tail    "-c"          1 2 "reading the dump to its end"
stage_fails openssl "-pass fd:3"  3 3 "decrypting it"
stage_fails tar     "--no-same-owner" 1 3 "unpacking it"
chk "and none of them left anything" "$(ls "$W/good" | tr '\n' ' ')$(ls -A "$W/tmp" | wc -l)" "${GOOD}0"

echo "== A database-only standalone archive =="
mkdir "$W/db"; DB_ARCH="$PROJ-$STAMP.sql.gz.enc"
cp "$W/x/$NAME/$DUMPNAME" "$W/db/$DB_ARCH"
OUT=$(engine s2 "$W/db/$DB_ARCH")
chk "it passes level 2" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON) $(kv "$OUT" VERIFY_RUN)" "pass  $DB_ARCH"
chk "and the words say nothing about files" "$(kv "$OUT" WORDS | grep -c 'files')" "0"
OUT=$(engine 3 "$W/db/$DB_ARCH")
chk "and level 3, with its rows" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_ROWS)" "pass t:500"
chk "leaving nothing" "$(ls "$W/db" | tr '\n' ' ')$(ls -A "$W/tmp" | wc -l) $(leftover_dbs)" "$DB_ARCH $DB_ARCH.keys.json 0 0"
rm -rf "${W:?}/bin"; mkdir "$W/bin"
printf '#!/bin/bash\necho "head: error writing: No space left on device" >&2; exit 1\n' > "$W/bin/head"; chmod +x "$W/bin/head"
OUT=$(PATH="$W/bin:$PATH" engine s2 "$W/db/$DB_ARCH")
chk "no room for its first bytes is said as that, not as no dump of PostgreSQL's" \
    "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON | grep -c 'No space left on device') $(kv "$OUT" VERIFY_REASON | grep -c 'look like')" "fail 1 0"
head -c $((DUMP_BYTES / 2)) "$W/x/$NAME/$DUMPNAME" > "$W/db/$DB_ARCH"
OUT=$(engine s2 "$W/db/$DB_ARCH")
chk "one cut short before it was sealed fails" "$(kv "$OUT" VERIFY_RESULT)" "fail"
cp "$W/x/half.sql.gz.enc" "$W/db/$DB_ARCH"
OUT=$(engine s2 "$W/db/$DB_ARCH")
chk "and one that stops half way, compressed and sealed whole" "$(kv "$OUT" VERIFY_RESULT) $(kv "$OUT" VERIFY_REASON | grep -c 'stops before the line')" "fail 1"

echo
echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"
[ $failed -eq 0 ]
