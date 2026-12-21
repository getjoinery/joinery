#!/usr/bin/env bash
# @joinery-test
# name: shell_scratch_databases
# tier: db
# env: dev-only
# needs: []
# timeout: 60
# covers: [public_html/tests/lib/scratch_databases.sh, public_html/tests/backups/*_gate.sh, public_html/plugins/server_manager/tests/restore_roundtrip_gate.sh]
#
# A killed shell gate's scratch database is dropped at the next start of the
# gate that made it, and nothing else is: not a live process's, not one of
# another shape (tests/lib/scratch_databases.sh). And every shell gate that
# makes a database named for its process says so there.
#
# Run: bash tests/integration/shell_scratch_databases_gate.sh

set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PUB="$(cd "$HERE/../.." && pwd)"
pass=0; fail=0
chk() { if [[ "$2" == "$3" ]]; then echo "  PASS: $1"; pass=$((pass+1)); else echo "  FAIL: $1 (got '$2', want '$3')"; fail=$((fail+1)); fi; }
has_db() { psql -U postgres -d postgres -XtAc "SELECT count(*) FROM pg_database WHERE datname = '$1'"; }
has_role() { psql -U postgres -d postgres -XtAc "SELECT count(*) FROM pg_roles WHERE rolname = '$1'"; }

if ! psql -U postgres -d postgres -XtAc 'SELECT 1' >/dev/null 2>&1; then
    echo "  SKIP: no PostgreSQL here signs in postgres"
    echo "RESULT: PASS 0 0"; exit 0
fi

# shellcheck source=../lib/scratch_databases.sh
. "$PUB/tests/lib/scratch_databases.sh"
unset PGUSER

# A process that has ended and been waited for: its number names nobody.
true & DEAD=$!; wait "$DEAD"
BASE="jt_ssd${$}"      # this run's own base, so no other run meets it
GONE="${BASE}_${DEAD}"; LIVE="${BASE}_$$"; INIT="${BASE}_1"; OTHER="${BASE}_${DEAD}_kept"; WORD="${BASE}_2026x"
ROLE_GONE="${BASE}_role_${DEAD}"; ROLE_LIVE="${BASE}_role_$$"
cleanup() {
    local d
    for d in "$GONE" "$LIVE" "$INIT" "$OTHER" "$WORD"; do dropdb -U postgres --if-exists "$d" >/dev/null 2>&1; done
    psql -U postgres -d postgres -Xq -c "DROP ROLE IF EXISTS \"$ROLE_GONE\"; DROP ROLE IF EXISTS \"$ROLE_LIVE\"" >/dev/null 2>&1
}
trap cleanup EXIT

echo "=== Whose process is gone ==="
scratch_process_is_gone "$DEAD"; chk "an ended process is gone" "$?" "0"
scratch_process_is_gone "$$"; chk "this one is not" "$?" "1"
scratch_process_is_gone 1; chk "nor is another user's, which may not be signalled" "$?" "1"

echo "=== Databases ==="
for d in "$GONE" "$LIVE" "$INIT" "$OTHER" "$WORD"; do createdb -U postgres -T template0 "$d"; done
chk "the leftovers exist to begin with" "$(has_db "$GONE")$(has_db "$LIVE")$(has_db "$INIT")$(has_db "$OTHER")$(has_db "$WORD")" "11111"
out="$(reclaim_scratch_databases "$BASE" 2>&1)"
chk "the dead process's database is dropped" "$(has_db "$GONE")" "0"
chk "and named" "$(grep -c "reclaimed scratch database $GONE" <<< "$out")" "1"
chk "a live process's is kept" "$(has_db "$LIVE")" "1"
chk "another user's live process's is kept" "$(has_db "$INIT")" "1"
chk "one with more after the number is kept" "$(has_db "$OTHER")" "1"
chk "one that ends in no number is kept" "$(has_db "$WORD")" "1"

echo "=== Roles ==="
psql -U postgres -d postgres -Xq -c "CREATE ROLE \"$ROLE_GONE\" NOLOGIN; CREATE ROLE \"$ROLE_LIVE\" NOLOGIN"
reclaim_scratch_roles "${BASE}_role_" >/dev/null 2>&1
chk "the dead process's role is dropped" "$(has_role "$ROLE_GONE")" "0"
chk "a live process's is kept" "$(has_role "$ROLE_LIVE")" "1"

echo "=== Every gate that makes one reclaims it ==="
# A name built as word_$$ or word_$SUF and then created.
found=0
while IFS= read -r file; do
    [[ "$file" == */shell_scratch_databases_gate.sh ]] && continue
    grep -qE 'createdb|CREATE DATABASE' "$file" || continue
    while IFS= read -r base; do
        found=$((found+1))
        chk "${file#"$PUB"/} reclaims $base" "$(grep -cE "^(PGUSER=postgres )?reclaim_scratch_databases( .*)? $base( |\$)" "$file")" "1"
    done < <(grep -oE '^[A-Z_]+="(jt|jy)[a-z_]*_(\$\$|\$SUF)"' "$file" | grep -v '^ROLE' | sed -E 's/^[A-Z_]+="//; s/_(\$\$|\$SUF)"$//')
done < <(find "$PUB/tests" "$PUB"/plugins/*/tests -name '*_gate.sh' -type f 2>/dev/null)
roundtrip="$PUB/plugins/server_manager/tests/restore_roundtrip_gate.sh"
while IFS= read -r base; do
    chk "the round trip reclaims the roles $base" "$(grep -cE "^PGUSER=postgres reclaim_scratch_roles .*\"$base\"" "$roundtrip")" "1"
done < <(grep -oE '^ROLE_[A-Z]="[^"]*\$SUF"' "$roundtrip" | sed -E 's/^ROLE_[A-Z]="//; s/\$SUF"$//')
chk "both its role names were met" "$(grep -cE '^ROLE_[A-Z]="[^"]*\$SUF"' "$roundtrip")" "2"
chk "and the scan met them (12 names in seven gates)" "$([[ $found -ge 12 ]] && echo yes || echo "$found")" "yes"

echo "RESULT: $([[ $fail -eq 0 ]] && echo PASS || echo FAIL) $pass $fail"
[[ $fail -eq 0 ]]
