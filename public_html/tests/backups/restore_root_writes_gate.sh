#!/bin/bash
# @joinery-test
# name: restore_root_writes
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/_restore_guard.sh, maintenance_scripts/sysadmin_tools/restore_chain.sh, maintenance_scripts/sysadmin_tools/restore_project.sh, maintenance_scripts/sysadmin_tools/backup_files.sh]
#
# What a restore writes as root, and where (_restore_guard.sh): root unpacks an
# archive only in a folder nobody else can write to, the web user's folders are
# filled by the web user itself, nothing is written through a link, and this
# machine's own files in config/ are never replaced. The restores here take the
# backup's code too (--with-code); restore_data_only_gate.sh is the other kind.
#
# Both scripts run whole, on copies whose /var/www/html and /run/joinery are
# scratch folders, by a made-up root: id says 0, and runuser notes what it was
# asked to run and what it would have handed on, then runs it.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

W=$(mktemp -d /tmp/jy_restore_root_XXXXXX)
trap 'rm -rf "${W:?}"' EXIT
T="$W/maintenance_scripts"; H="$W/html"; AWAY="$W/away"
mkdir -p "$T" "$H" "$W/run" "$W/bin" "$W/public_html"
cp -a "$ROOT/maintenance_scripts/sysadmin_tools" "$ROOT/maintenance_scripts/install_tools" "$T/"
sed -i -e "s#/var/www/html#$H#g" -e "s#/run/joinery#$W/run#g" \
    "$T/sysadmin_tools/restore_chain.sh" "$T/sysadmin_tools/restore_project.sh" "$T/sysadmin_tools/host_runner_lock.sh" "$T/install_tools/_restore_guard.sh"
for f in install_tools/fix_permissions.sh sysadmin_tools/reconcile_site.sh; do
    printf '#!/bin/bash\necho "%s $*" >> "%s/called"\n' "${f##*/}" "$W" > "$T/$f"; chmod 755 "$T/$f"
done

# Notes every folder the scripts make, for "nothing is left behind": another restore's are not this one's.
printf '#!/bin/bash\nmade="$(/usr/bin/mktemp "$@")" || exit 1\nprintf "%%s\\n" "$made" >> "%s/made"\nprintf "%%s\\n" "$made"\n' "$W" > "$W/bin/mktemp"; : > "$W/made"
left_behind() { while IFS= read -r f; do [ ! -d "$f" ] || echo "$f"; done < "$W/made" | wc -l; }
cat > "$W/bin/id" <<E2
#!/bin/bash
[ "\$*" = "-u" ] && { echo 0; exit 0; }
exec /usr/bin/id "\$@"
E2
cat > "$W/bin/runuser" <<E2
#!/bin/bash
[ "\$1 \$2 \$3" = "-u www-data --" ] || exit 9
shift 3
[ -f "$W/no_web_user" ] && exit 1
open=""; for n in 3 8 9; do [ -e "/proc/self/fd/\$n" ] && open="\$open\$n"; done
echo "\$1 fds=[\$open] secret=[\${SECRET:-}] in \$(pwd) : \$*" >> "$W/web"
exec "\$@"
E2
printf '#!/bin/bash\nexit 0\n' > "$W/bin/chown"
chmod 755 "$W/bin/"*
as_root() { SECRET=word PATH="$W/bin:$PATH" "$@"; }

echo "== Where an archive may be unpacked =="
( SUDO=""; . "$T/install_tools/_restore_guard.sh"
  mkdir -p "$W/open/mine" "$W/mine"; chmod 775 "$W/open"; chmod 700 "$W/open/mine" "$W/mine"
  restore_only_ours "$W/mine" && echo mine
  restore_only_ours "$W/open" || echo "not open"
  restore_only_ours "$W/open/mine" || echo "nor below it" ) > "$W/said" 2>&1
chk "a folder only its owner writes to; not one a group may write to, nor one inside it" \
    "$(tr '\n' ',' < "$W/said")" "mine,not open,nor below it,"
S="$( SUDO=""; PATH="$W/bin:$PATH"; . "$T/install_tools/_restore_guard.sh"; restore_stage_dir site "$W/open" )"
chk "root never unpacks beside an archive another account can reach" \
    "$(dirname "$S")|$(stat -c %a "$S")" "/var/tmp|700"
rmdir "$S"
mkdir "$W/mine/.restore_killed" "$W/mine/.restore_runing"; touch -d '2 days ago' "$W/mine/.restore_killed"
S="$( SUDO=sudo; . "$T/install_tools/_restore_guard.sh"; restore_stage_dir "" "$W/mine" )"
chk "in a folder that is its alone it does, and what a killed restore left there two days ago goes" \
    "$(dirname "$S")|$(ls -A "$W/mine" | grep -vxF "$(basename "$S")")" "$W/mine|.restore_runing"
S="$( SUDO=""; . "$T/install_tools/_restore_guard.sh"; restore_stage_dir site "$W/open" )"
chk "an account with only its own rights unpacks beside it" "$(dirname "$S")" "$W/open"
rmdir "$S"

# A site's backup holding what no site has a reason to keep, and the live site
# it is restored over, with links where backed-up names belong.
site_from() {  # DIR
    mkdir -p "$1/config/sub" "$1/public_html" "$1/maintenance_scripts" "$1/uploads/a" "$1/static_files"
    echo "the backup's" > "$1/config/settings.txt"; echo "the backup's" > "$1/config/sub/f"
    echo "the backup's" > "$1/public_html/index.php"; echo "the backup's" > "$1/public_html/run"; chmod 4755 "$1/public_html/run"
    mkdir -p "$1/public_html/utils"; echo '<?php echo "engine ", $argv[2] === getcwd() ? "" : basename($argv[2]), "\n";' > "$1/public_html/utils/restore_objects.php"
    echo "the backup's" > "$1/maintenance_scripts/x.sh"; echo "the backup's" > "$1/uploads/a/f"; echo "the backup's" > "$1/static_files/f"
    ln -s index.php "$1/public_html/kept_link"
    ln -s "$AWAY/file" "$1/config/Globalvars_site.php"; ln -s "$AWAY/file" "$1/config/linked"
    ln -s "$AWAY/dir" "$1/config/sub/deep"; ln -s "$AWAY/dir" "$1/linked_top"; mkfifo "$1/public_html/pipe"
}
live_site() {  # DIR
    rm -rf "${1:?}" "${AWAY:?}"; mkdir -p "$1/config/backup-ledger" "$1/config/sub" "$1/public_html" "$1/uploads" "$1/storage" "$AWAY/dir"
    echo "elsewhere" > "$AWAY/file"; echo "elsewhere" > "$AWAY/dir/f"
    echo "this machine's" > "$1/config/Globalvars_site.php"; echo "this machine's" > "$1/config/backup-ledger/site.json"
    echo "old" > "$1/public_html/index.php"; echo "old" > "$1/public_html/gone.php"; echo "old" > "$1/config/gone.txt"
    ln -s "$AWAY/file" "$1/config/settings.txt"; ln -s "$AWAY/file" "$1/maintenance_scripts"
    rmdir "$1/config/sub"; ln -s "$AWAY/dir" "$1/config/sub"
}
away() { echo "$(cat "$AWAY/file")|$(ls "$AWAY/dir")|$(cat "$AWAY/dir/f")"; }
judge() {  # WHAT
    chk "$1: nothing outside the site was written" "$(away)" "elsewhere|f|elsewhere"
    chk "$1: this machine's own config and ledger stand" \
        "$(cat "$H/site/config/Globalvars_site.php")|$(cat "$H/site/config/backup-ledger/site.json")|$([ -L "$H/site/config/Globalvars_site.php" ] && echo link)" "this machine's|this machine's|"
    chk "$1: no link came along to the site root or into config/, and no pipe" \
        "$(find "$H/site" \( -maxdepth 1 -o -path '*/config/*' \) -type l | wc -l)|$(find "$H/site" ! -type f ! -type d ! -type l | wc -l)" "0|0"
    chk "$1: what the backup holds is there, in real folders" \
        "$(cat "$H/site/config/settings.txt" "$H/site/config/sub/f" "$H/site/public_html/index.php" "$H/site/maintenance_scripts/x.sh" "$H/site/uploads/a/f" "$H/site/static_files/f" | sort -u)" "the backup's"
    chk "$1: a link in the code stays, and no file runs as its owner" \
        "$(readlink "$H/site/public_html/kept_link")|$(find "$H/site" -perm /6000 | wc -l)" "index.php|0"
    chk "$1: the web user filled its own folders and no others, handed no key, lock or setting" \
        "$(grep -c '^tar ' "$W/web")|$(grep '^tar ' "$W/web" | grep -c 'config\|public_html')|$(grep '^tar ' "$W/web" | grep -vc 'fds=\[\] secret=\[\]')" "$2|0|0"
    chk "$1: nothing is left behind" "$(left_behind)|$(ls -d "$H"/site/*/.restore_incoming 2>/dev/null | wc -l)" "0|0"
}

echo "== restore_chain.sh =="
mkdir -p "$W/arts" "$W/src"
site_from "$W/src/site"
head -c 32 /dev/urandom | base64 > "$W/key"
run() {  # SEQ : one run of the chain, and its manifest entry
    bash "$T/sysadmin_tools/backup_files.sh" site --project-dir "$W/src/site" --output-dir "$W/arts" --name "files-000$1" \
        --snar "$W/snar" --key-file "$W/key" 2>/dev/null > "$W/run$1"
}
run 0
touch -d '+2 seconds' "$W/src/site/uploads/a/f"; mkdir -p "$W/src/site/storage"; echo "the backup's" > "$W/src/site/storage/born_later"; rm -f "$W/src/site/public_html/run"
run 1
python3 - "$W" <<'PY'
import json, os, sys
w = sys.argv[1]
runs = []
for n in (0, 1):
    got = dict(l.rstrip('\n').split('=', 1) for l in open('%s/run%d' % (w, n)) if '=' in l)
    runs.append({'seq': n, 'level': int(got['LEVEL']), 'time': '2026-08-02T12:0%d:00Z' % n, 'artifacts': {'files': {
        'name': os.path.basename(got['ARCHIVE']), 'bytes': int(got['BYTES']), 'sha256': got['SHA256']}}})
json.dump({'version': 1, 'chain_id': 'chain-20260802_120000', 'slug': 'site', 'created': '2026-08-02T12:00:00Z',
           'updated': '2026-08-02T12:01:00Z', 'runs': runs}, open(w + '/arts/manifest.json', 'w'))
PY
live_site "$H/site"; ln -s "$AWAY/dir" "$H/site/uploads/a"; echo "old" > "$H/site/uploads/gone.jpg"
CHAIN=(bash "$T/sysadmin_tools/restore_chain.sh" site --artifacts "$W/arts" --key-file "$W/key" --with-code --force --skip-database --skip-reconcile)
: > "$W/web"; as_root "${CHAIN[@]}" > "$W/said" 2>&1; rc=$?
chk "a chain of two runs is restored" "$rc" "0"
judge "chain" 2
chk "chain: what a run no longer holds is gone, in data, code and config/; a folder born in a later run is there" \
    "$(ls "$H/site/uploads/gone.jpg" "$H/site/public_html/gone.php" "$H/site/public_html/run" "$H/site/config/gone.txt" 2>/dev/null | wc -l)|$(cat "$H/site/storage/born_later")" "0|the backup's"
chk "chain: each thing left out is named" "$(grep -c 'left out .*config/Globalvars_site.php\|left out config/linked\|left out config/sub/deep\|left out linked_top\|left out public_html/pipe' "$W/said")" "5"

live_site "$H/site"; cp -a "$H/site" "$W/before"
mkdir "$W/notar"; printf '#!/bin/bash\n[[ "$1" == --list ]] && exit 2\nexec %q "$@"\n' "$(command -v tar)" > "$W/notar/tar"; chmod 755 "$W/notar/tar"
SECRET=word PATH="$W/notar:$W/bin:$PATH" "${CHAIN[@]}" > "$W/said" 2>&1; rc=$?
chk "an archive whose list of the site cannot be read stops it with nothing changed" \
    "$([ $rc -ne 0 ] && echo stopped)|$(grep -c 'nothing was restored' "$W/said")|$(diff -r --no-dereference "$W/before" "$H/site" && echo same)" "stopped|1|same"

live_site "$H/site"; mkdir -p "$W/objects"; echo x > "$W/arts/objects-0001.json.gz"; : > "$W/web"
as_root "${CHAIN[@]}" --objects "$W/objects" > "$W/said" 2>&1; rc=$?
chk "offloaded files are brought home by the web user, handed no key, lock or setting" \
    "$rc|$(grep -c '^engine objects-0001.json.gz$' "$W/said")|$(grep -c '^php fds=\[\] secret=\[\].*utils/restore_objects.php --index' "$W/web")" "0|1|1"
rm -f "$W/arts/objects-0001.json.gz"

live_site "$H/site"; touch "$W/no_web_user"
as_root "${CHAIN[@]}" > "$W/said" 2>&1; rc=$?
rm -f "$W/no_web_user"
chk "a web user that cannot be asked: nothing is restored, and root does not do it instead" \
    "$rc|$(cat "$H/site/public_html/index.php")|$(ls "$H/site/uploads" | wc -l)|$(grep -c 'Nothing was restored' "$W/said")" "1|old|0|1"

live_site "$H/site"; head -c 40000 /dev/urandom > "$W/arts/short"; cp -a "$W/arts" "$W/arts_short"
F1=$(sed -n 's/^ARCHIVE=//p' "$W/run1"); head -c $(( $(stat -c %s "$F1") - 64 )) "$F1" > "$W/arts_short/$(basename "$F1")"
python3 - "$W/arts_short" "$(basename "$F1")" <<'PY'
import hashlib, json, os, sys
d, name = sys.argv[1:]
m = json.load(open(d + '/manifest.json')); p = os.path.join(d, name)
m['runs'][1]['artifacts']['files'].update(bytes=os.path.getsize(p), sha256=hashlib.sha256(open(p, 'rb').read()).hexdigest())
json.dump(m, open(d + '/manifest.json', 'w'))
PY
as_root bash "$T/sysadmin_tools/restore_chain.sh" site --artifacts "$W/arts_short" --key-file "$W/key" --with-code --force --skip-database --skip-reconcile > "$W/said" 2>&1; rc=$?
chk "an archive that cannot be unpacked whole stops it with nothing changed" \
    "$rc|$(cat "$H/site/public_html/index.php")|$(ls "$H/site/uploads" | wc -l)|$(grep -c 'nothing was restored' "$W/said")" "1|old|0|1"

echo "== restore_project.sh =="
mkdir -p "$W/whole/site-20260101_000000"
site_from "$W/whole/site-20260101_000000/project_files"; echo x > "$W/whole/site-20260101_000000/NO_DATABASE.txt"
mkdir -p "$W/whole/site-20260101_000000/project_files/config/backup-ledger"; echo "the backup's" > "$W/whole/site-20260101_000000/project_files/config/backup-ledger/site.json"
mkdir -p "$W/backups"; chmod 777 "$W/backups"; tar -C "$W/whole" -czf "$W/backups/site.tar.gz" site-20260101_000000
live_site "$H/site"; ln -s "$AWAY/dir" "$H/site/uploads/a"; echo "newer" > "$H/site/uploads/newer.jpg"
: > "$W/web"; as_root bash "$T/sysadmin_tools/restore_project.sh" site "$W/backups/site.tar.gz" --with-code --force --domain x.example > "$W/said" 2>&1; rc=$?
chk "a whole-site archive is restored" "$rc" "0"
judge "archive" 1
chk "archive: what is newer than the backup stays" "$(cat "$H/site/uploads/newer.jpg")|$(cat "$H/site/public_html/gone.php")" "newer|old"

echo "== restore_lay_down: a folder in a live one's place =="
( SUDO=""; . "$T/install_tools/_restore_guard.sh"
  mkdir -p "$W/new/sub" "$W/live/sub" "$W/live/kept"; echo new > "$W/new/f"; echo old > "$W/live/f"; echo old > "$W/live/gone"; echo kept > "$W/live/kept/f"
  was=$(stat -c %i "$W/live"); restore_lay_down "$W/new" "$W/live" kept
  echo "$?|$(cat "$W/live/f")|$(cat "$W/live/kept/f")|$(ls -A "$W/live" | tr '\n' ' ')|$([ "$was" = "$(stat -c %i "$W/live")" ] && echo same)" ) > "$W/said" 2>&1
chk "the live folder itself stays (it may be a mount), and so does what is to be kept" "$(cat "$W/said")" "0|new|kept|f kept sub |same"

echo
echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"
[ $failed -eq 0 ]
