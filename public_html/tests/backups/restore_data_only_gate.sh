#!/bin/bash
# @joinery-test
# name: restore_data_only
# tier: safe
# parallel: true
# env: any
# needs: []
# slow: true
# timeout: 120
# covers: [maintenance_scripts/install_tools/_restore_guard.sh, maintenance_scripts/sysadmin_tools/finish_restore.sh, maintenance_scripts/sysadmin_tools/restore_chain.sh, maintenance_scripts/sysadmin_tools/restore_project.sh]
#
# A restore over a site brings back the data and keeps the server's own code:
# the database and the web user's folders, nothing of the backup's public_html,
# maintenance_scripts or config/. The owner's own plugins and themes are kept
# aside, and the database is brought up to the server's code. With the code
# only for --with-code, a rehearsal, and a dormant copy of another site.
#
# The scripts run whole, on copies whose folders are scratch ones, by a made-up
# root (id says 0; runuser notes what it is asked to run, then runs it). The
# site's own PHP tools, the database engine and the fetch are stand-ins that
# note the call; tests/core/restored_packages_test.php is the judge's own test.
set -uo pipefail

# The two scripts at the same time, each on a made-up site of its own.
if [ $# -eq 0 ]; then
    said=$(mktemp -d /tmp/jy_restore_data_XXXXXX); trap 'rm -rf "${said:?}"' EXIT
    for part in chain project; do bash "${BASH_SOURCE[0]}" "$part" > "$said/$part" 2>&1 & done
    wait
    cat "$said/chain" "$said/project"
    passed=$(cat "$said"/* | grep -c '^  PASS: '); failed=$(cat "$said"/* | grep -c '^  FAIL: ')
    [ "$(cat "$said"/* | grep -c '^done$')" = 2 ] || failed=$((failed+1))
    echo
    echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"
    [ $failed -eq 0 ]; exit
fi
PART="$1"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
        tail -5 "$W/said" | sed 's/^/        /'
    fi
}

W=$(mktemp -d /tmp/jy_restore_data_XXXXXX)
trap 'rm -rf "${W:?}"' EXIT
T="$W/maintenance_scripts"; H="$W/html"
mkdir -p "$T" "$H" "$W/run" "$W/bin" "$W/states/site"
cp -a "$ROOT/maintenance_scripts/sysadmin_tools" "$ROOT/maintenance_scripts/install_tools" "$T/"
sed -i -e "s#/var/www/html#$H#g" -e "s#/run/joinery#$W/run#g" \
    "$T/sysadmin_tools/restore_chain.sh" "$T/sysadmin_tools/restore_project.sh" "$T/sysadmin_tools/finish_restore.sh" "$T/sysadmin_tools/host_runner_lock.sh" "$T/install_tools/_restore_guard.sh"
sed -i "s#^    SS_SITES_DIR=.*#    SS_SITES_DIR='$W/states'#" "$T/install_tools/_site_state.sh"
# The folders of this test are as good as root's own, so the scripts unpack beside the made-up site.
sed -i "s/|| \"\$owner\" == \"\$(id -u)\" \]\]/|| \"\$owner\" == \"$(id -u)\" ]]/" "$T/install_tools/_restore_guard.sh"
# Notes the call: the step's name, who ran it, and its words.
stand_in() {  # FILE NAME
    printf '#!/bin/bash\n[ "${1:-}" = --check ] && exit 0\necho "%s $*" >> "%s/called"\n[ ! -e "%s/fails_%s" ]\n' "$2" "$W" "$W" "$2" > "$1"; chmod 755 "$1"
}
stand_in "$T/install_tools/fix_permissions.sh" permissions
stand_in "$T/install_tools/_reconcile_upgradable_assets.sh" fetch
stand_in "$T/sysadmin_tools/reconcile_site.sh" reconcile
stand_in "$T/sysadmin_tools/restore_database.sh" database

printf '#!/bin/bash\n[ "$*" = "-u" ] && { echo 0; exit 0; }\nexec /usr/bin/id "$@"\n' > "$W/bin/id"
cat > "$W/bin/runuser" <<E2
#!/bin/bash
[ "\$1 \$2 \$3" = "-u www-data --" ] || exit 9
shift 3
# A command of the web user's that fails: nothing of it is done (fails_web), or all of it (fails_web_after).
# One the restore is stopped in, half done (stops_web): the signal goes to the script, as an operator's does.
[ ! -s "$W/stops_web" ] || [[ "\$*" != \$(cat "$W/stops_web") ]] || { "\$@" | head -c 20000; kill "-\$(cat "$W/outlives_by")" "\$(cat "$W/pid")"; exit 2; }
[ ! -s "$W/outlives_web" ] || [[ "\$*" != \$(cat "$W/outlives_web") ]] || { kill "-\$(cat "$W/outlives_by")" "\$(cat "$W/pid")"; sleep 0.7; "\$@"; rc=\$?; touch "$W/outlived"; exit \$rc; }
[ ! -s "$W/fails_web" ] || [[ "\$*" != \$(cat "$W/fails_web") ]] || { [ "\$1" != tar ] || cat > /dev/null; exit 2; }
[ ! -s "$W/fails_web_after" ] || [[ "\$*" != \$(cat "$W/fails_web_after") ]] || { "\$@"; exit 2; }
AS_WEB=web exec "\$@"
E2
printf '#!/bin/bash\nexit 0\n' > "$W/bin/chown"
# Notes every folder the scripts make, for "nothing is left behind": another restore's are not this one's.
printf '#!/bin/bash\nmade="$(/usr/bin/mktemp "$@")" || exit 1\nprintf "%%s\\n" "$made" >> "%s/made"\n[ ! -e "%s/plants" ] || [[ "$made" != *.part ]] || mkdir "${made%%.part}.tar"\nprintf "%%s\\n" "$made"\n' "$W" "$W" > "$W/bin/mktemp"; : > "$W/made"
# Notes what is flushed to the disk, by the kind of thing it is.
printf '#!/bin/bash\necho "$* " | sed "s#[^ ]*/##g; s#-kept-by-a-restore-......##" >> "%s/flushed"\n[ ! -e "%s/fails_flush" ]\n' "$W" "$W" > "$W/bin/sync"
# Counted: folders, and the file an earlier restore's packages are held in, whole or not. What a process that outlives the script by a moment clears away itself is not.
left_behind() { { while IFS= read -r f; do [ ! -d "$f" ] || echo "$f"; done < "$W/made"; ls -d "$H/"site-kept-by-a-restore-* 2>/dev/null; } | wc -l; }
chmod 755 "$W/bin/"*
as_root() { PATH="$W/bin:$PATH" "$@"; }

# The backed-up site: every kind of entry a site root has, each file saying whose it is.
B="$W/src/site"
mkdir -p "$B/public_html/plugins/forked/sub" "$B/public_html/plugins/ownmade" "$B/public_html/theme/mine" "$B/maintenance_scripts" "$B/config" "$B/uploads/a" "$B/static_files" "$B/extra"
for f in public_html/index.php public_html/plugins/forked/f.php public_html/plugins/forked/sub/g.php public_html/plugins/forked/FORK_RECORD public_html/plugins/ownmade/o.php public_html/theme/mine/t.css \
         maintenance_scripts/x.sh config/Globalvars_site.php config/planted.php uploads/a/f static_files/f extra/e; do echo "the backup's" > "$B/$f"; done
echo 0.8.100 > "$B/public_html/VERSION"
# A link in a package of the owner's stays a link, and what it points at is not read.
echo secret > "$W/secret"; ln -s "$W/secret" "$B/public_html/theme/mine/link"
printf 'out\tplugin\tforked\nkeep\tplugin\townmade\nkeep\ttheme\tmine\nnote\tplugins/odd is no plugin\n' > "$W/judge_says"

live_site() {
    rm -rf "${H:?}/site"; : > "$W/called"; rm -f "$W/fails_"*
    mkdir -p "$H/site/public_html/utils" "$H/site/public_html/plugins/forked" "$H/site/config" "$H/site/maintenance_scripts" "$H/site/uploads" "$H/site/storage"
    for f in public_html/index.php public_html/newer.php public_html/plugins/forked/f.php config/Globalvars_site.php config/newer.txt maintenance_scripts/x.sh storage/s; do echo "the server's" > "$H/site/$f"; done
    echo "${1:-0.8.200}" > "$H/site/public_html/VERSION"
    for f in restored_packages update_database; do
        printf '<?php file_put_contents("%s/called", "%s " . implode(" ", array_slice($argv, 1)) . " by " . (getenv("AS_WEB") ?: "root") . "\\n", FILE_APPEND);\n' "$W" "$f" > "$H/site/public_html/utils/$f.php"
        printf 'if (($argv[1] ?? "") === "--judge") { echo is_file($argv[2] . "/plugins/ownmade/o.php") ? file_get_contents("%s/judge_says") : ""; exit((int)is_file("%s/fails_judge")); }\nexit((int)(is_file("%s/fails_%s") || is_file("%s/fails_" . ltrim($argv[1] ?? "", "-"))));\n' "$W" "$W" "$W" "$f" "$W" >> "$H/site/public_html/utils/$f.php"
    done
    printf '<?php file_put_contents("%s/called", "objects\\n", FILE_APPEND);\n' "$W" > "$H/site/public_html/utils/restore_objects.php"
}
# A package an earlier restore kept, which nobody has answered about, and where the last restore put it.
earlier() { mkdir -p "$H/site/uploads/restored_packages/plugin/earlier"; echo "an earlier restore's" > "$H/site/uploads/restored_packages/plugin/earlier/e.php"; : > "$W/made"; }
# A command that goes on after the script got its signal (outlives_web; the signal: outlives_by).
outlived() { for _ in {1..50}; do [ ! -e "$W/outlived" ] || break; sleep 0.1; done; rm -f "$W/outlived" "$W/outlives_web"; }
held() { ls -d "$H/"site-kept-by-a-restore-* 2>/dev/null; }
PUT_BACK='tar -C /*'      # the web user's tar that puts it back, and no other
# The steps in order, each without its folder names; putting permissions right is none.
steps() { grep -v '^permissions' "$W/called" | sed -e "s#--judge .*/public_html#--judge DIR#" -e 's/^\(reconcile\|database\|fetch\).*/\1/' | tr '\n' ','; }
code_of() { ( cd "$H/site" && find . -path ./uploads -prune -o -path ./storage -prune -o -path ./static_files -prune -o -type f -print | sort | while read -r f; do echo "$f $(md5sum < "$f")"; done ); }
kept() { ( cd "$H/site/uploads/restored_packages" 2>/dev/null && find . -type f | LC_ALL=C sort | tr '\n' ' ' ); }
KEPT='./plugin/forked/f.php ./plugin/forked/sub/g.php ./plugin/ownmade/o.php ./theme/mine/t.css '
UP='restored_packages --step-out plugin:forked by root,update_database --upgrade by web,restored_packages --hold by web,fetch,restored_packages --say by web,'
WHOLE='restored_packages --judge DIR by root,database,restored_packages --step-out plugin:forked by root,update_database --upgrade by web,restored_packages --hold by web,fetch,restored_packages --say by web,reconcile,'

if [ "$PART" = chain ]; then
echo "== restore_chain.sh =="
mkdir -p "$W/arts"
head -c 32 /dev/urandom | base64 > "$W/key"
bash "$T/sysadmin_tools/backup_files.sh" site --project-dir "$B" --output-dir "$W/arts" --name files-0000 --snar "$W/snar" --key-file "$W/key" 2>/dev/null > "$W/run0"
echo dump > "$W/arts/db-0000.sql.gz.enc"
python3 - "$W" <<'PY'
import hashlib, json, os, sys
w = sys.argv[1]
got = dict(l.rstrip('\n').split('=', 1) for l in open(w + '/run0') if '=' in l)
db = open(w + '/arts/db-0000.sql.gz.enc', 'rb').read()
json.dump({'version': 1, 'chain_id': 'chain-20260802_120000', 'slug': 'site', 'created': '2026-08-02T12:00:00Z', 'updated': '2026-08-02T12:00:00Z',
           'runs': [{'seq': 0, 'level': 0, 'time': '2026-08-02T12:00:00Z', 'artifacts': {
               'files': {'name': os.path.basename(got['ARCHIVE']), 'bytes': int(got['BYTES']), 'sha256': got['SHA256']},
               'db': {'name': 'db-0000.sql.gz.enc', 'bytes': len(db), 'sha256': hashlib.sha256(db).hexdigest()}}}]}, open(w + '/arts/manifest.json', 'w'))
PY
CHAIN=(bash "$T/sysadmin_tools/restore_chain.sh" site --artifacts "$W/arts" --key-file "$W/key" --force --domain x.example)
chain() { as_root "${CHAIN[@]}" "$@" > "$W/said" 2>&1; rc=$?; }
# The same restore with its process id noted first, for what stops it.
chain_stopped() { as_root bash -c 'echo $$ > "$1/pid"; shift; exec "$@"' _ "$W" "${CHAIN[@]}" > "$W/said" 2>&1; rc=$?; }

live_site 0.8.100; was="$(code_of)"; chain
chk "a restore with the words an older agent uses goes through, on the release the backup was taken on" "$rc" "0"
chk "the code, config/ and maintenance_scripts are the server's, to the byte" "$([ "$(code_of)" = "$was" ] && echo same)" "same"
chk "the uploaded files are the backup's; a folder of data the backup has none of stays" "$(cat "$H/site/uploads/a/f" "$H/site/static_files/f" | sort -u)|$(cat "$H/site/storage/s")" "the backup's|the server's"
chk "what is the owner's own is kept aside, without the record a fork keeps of itself" "$(kept)" "$KEPT"
chk "a link in it is kept as a link" "$(readlink "$H/site/uploads/restored_packages/theme/mine/link")" "$W/secret"
chk "each step once, in this order, and the site's own code only as the web user" "$(steps)" "$WHOLE"
chk "what is not restored is named, and so is what the judge notes" "$(grep -c 'in no such place: extra$' "$W/said")|$(grep -c 'plugins/odd is no plugin' "$W/said")|$([ -e "$H/site/extra" ] && echo there)" "1|1|"
chk "nothing is left behind" "$(grep -c . "$W/made" | grep -vx 0 > /dev/null && left_behind)" "0"

live_site; was="$(code_of)"; chain --skip-database
chk "without the database no copy makes way and nothing is brought up" "$rc|$(steps)|$(kept)" "0|restored_packages --judge DIR by root,reconcile,|$KEPT"

live_site; : > "$W/fails_update_database"; chain
chk "a database that cannot be brought up is a failed restore that says what to run" "$rc|$(grep -c "run this to finish: bash $H/site/maintenance_scripts/sysadmin_tools/finish_restore.sh site plugin:forked\$" "$W/said")|$(grep -c RESTORE_OK "$W/said")" "1|1|0"
chk "and still does what does not need it" "$(steps)" "restored_packages --judge DIR by root,database,restored_packages --step-out plugin:forked by root,update_database --upgrade by web,reconcile,"
finish() { : > "$W/called"; as_root bash "$T/sysadmin_tools/finish_restore.sh" "$@" > "$W/said" 2>&1; rc=$?; }
finish site plugin:forked
chk "the command, while the cause stands" "$rc|$(grep -c RESTORE_FINISHED "$W/said")|$(grep -c 'finish_restore.sh site plugin:forked$' "$W/said")" "1|0|1"
rm -f "$W/fails_update_database"; finish site plugin:forked
chk "once it is gone it does all that is left" "$rc|$(tail -n 1 "$W/said")|$(steps)" "0|RESTORE_FINISHED|$UP"
finish site 'plugin:../../config'; chk "it takes no name that is no package's" "$rc|$(steps)" "1|"
finish ../site; a=$rc; finish other; chk "nor a site that is not here" "$a|$rc|$(steps)" "1|1|"
live_site; : > "$W/fails_fetch"; chain
chk "a fetch that fails is not itself a failed restore" "$rc|$(steps)" "0|$WHOLE"
live_site; : > "$W/fails_say"; chain
chk "a plugin that is on with no files here is" "$rc|$(grep -c 'finish_restore.sh site plugin:forked$' "$W/said")|$(steps)" "1|1|$WHOLE"

live_site; mkdir -p "$H/site/uploads/restored_packages/plugin/earlier" "$H/site/uploads/restored_packages/plugin/ownmade"
echo "an earlier restore's" | tee "$H/site/uploads/restored_packages/plugin/earlier/e.php" > "$H/site/uploads/restored_packages/plugin/ownmade/old.php"
touch "$H/site/uploads/restored_packages/plugin/earlier.shipped" "$H/site/uploads/restored_packages/plugin/ownmade.shipped"; chain
chk "what an earlier restore kept still waits, with its answer; one this backup has too is this backup's" "$rc|$(kept)|$(cat "$H/site/uploads/restored_packages/plugin/earlier/e.php")" \
    "0|./plugin/earlier.shipped ./plugin/earlier/e.php $KEPT|an earlier restore's"

live_site; earlier; echo 'tar --incremental*' > "$W/fails_web_after"; chain
chk "a replay that fails part way leaves it where it was, and nothing beside the site" "$rc|$(kept)|$(left_behind)|$(steps)" "1|./plugin/earlier/e.php |0|restored_packages --judge DIR by root,"
rm -f "$W/fails_web_after"; chain
chk "the same restore run again has it too" "$rc|$(kept)" "0|./plugin/earlier/e.php $KEPT"
live_site; earlier; echo "$PUT_BACK" > "$W/fails_web"; chain
chk "where it cannot be put back the file stays, only the restore's to write, and the command is said" \
    "$rc|$(kept)|$(stat -c '%a' "$(held)")|$([ "$(dirname "$(held)")" = "$(dirname "$(grep -m 1 '/\.restore_' "$W/made")")" ] && echo beside)|$(grep -c "They are in $(held)\. .*runuser -u www-data -- .*< $(held) && rm -f $(held)\$" "$W/said")|$(left_behind)" "1||600|beside|1|1"
rm -f "$W/fails_web"; as_root bash -c "$(sed -n 's/.*to put them back: //p' "$W/said")"
chk "the command puts it back, and the next restore has nothing left to put back" "$(kept)|$(cat "$H/site/uploads/restored_packages/plugin/earlier/e.php")|$(held)" "./plugin/earlier/e.php |an earlier restore's|"
for cannot in 'sh -c test ! -d *' 'sh -c cd *'; do
    live_site; earlier; rm -rf "${W:?}/before0"; cp -a "$H/site" "$W/before0"; echo "$cannot" > "$W/fails_web"; chain
    chk "one that cannot be read stops it with nothing changed (${cannot%% \**})" "$rc|$(diff -r "$W/before0" "$H/site" && echo same)|$(left_behind)" "1|same|0"
done
live_site; earlier; head -c 200000 /dev/urandom > "$H/site/uploads/restored_packages/plugin/earlier/large"; was="$(md5sum < "$H/site/uploads/restored_packages/plugin/earlier/large")"
echo TERM > "$W/outlives_by"; echo 'sh -c cd *' > "$W/stops_web"; chain_stopped; rm -f "$W/stops_web"
chk "one stopped while it writes the file leaves the packages whole, and says nothing of them" \
    "$rc|$([ "$(md5sum < "$H/site/uploads/restored_packages/plugin/earlier/large")" = "$was" ] && echo whole)|$(kept)|$(left_behind)|$(grep -c 'earlier restore kept' "$W/said")" "143|whole|./plugin/earlier/e.php ./plugin/earlier/large |0|0"
live_site; earlier; echo 'tar --incremental*' > "$W/outlives_web"; chain_stopped; outlived
chk "one stopped while the uploads are replaced: the packages are put back once that step has ended, not under it" "$rc|$(kept)|$(left_behind)" "143|./plugin/earlier/e.php |0"
# Killed, it clears nothing away: the next restore does, and puts back what is whole.
live_site; earlier; echo KILL > "$W/outlives_by"; echo 'tar --incremental*' > "$W/outlives_web"; chain_stopped; outlived
a="$rc|$(kept)|$(held | wc -l)"; chain
chk "one killed there: the next restore puts them back" "$a|$rc|$(kept)|$(held | wc -l)" "137||1|0|./plugin/earlier/e.php $KEPT|0"
live_site; earlier; head -c 200000 /dev/urandom > "$H/site/uploads/restored_packages/plugin/earlier/large"; was="$(md5sum < "$H/site/uploads/restored_packages/plugin/earlier/large")"
echo 'sh -c cd *' > "$W/stops_web"; chain_stopped; rm -f "$W/stops_web"; a="$rc|$(held | wc -l)"; chain
chk "one killed while it writes the file: the next one throws the half away" "$a|$rc|$([ "$(md5sum < "$H/site/uploads/restored_packages/plugin/earlier/large")" = "$was" ] && echo whole)|$(held | wc -l)" "137|1|0|whole|0"
# One cut short (a disk that lost its end): what still waits in its place is not touched, by the next restore or by the command.
for cut in 0 20480; do
    live_site; earlier; head -c 200000 /dev/urandom > "$H/site/uploads/restored_packages/plugin/earlier/large"; rm -rf "${W:?}/before0"; cp -a "$H/site" "$W/before0"
    tar -C "$H/site/uploads/restored_packages" -cf - ./plugin/earlier | head -c "$cut" > "$H/site-kept-by-a-restore-CutCut.tar"; chain
    a="$rc|$(diff -r "$W/before0" "$H/site" && echo same)"; as_root bash -c "$(sed -n 's/.*to put them back: //p' "$W/said")" 2>/dev/null
    chk "one cut at $cut bytes stops the restore with nothing changed" "$a|$(diff -r "$W/before0" "$H/site" && echo same)|$(held)" "1|same|same|$H/site-kept-by-a-restore-CutCut.tar"
    rm -f "$H/site-kept-by-a-restore-CutCut.tar"
done
live_site; earlier; : > "$W/flushed"; chain
chk "each copy is on the disk before the other one goes" "$rc|$(tr -s ' \n' ' ' < "$W/flushed")" "0|-- site.part -- html -f -- restored_packages "
live_site; earlier; rm -rf "${W:?}/before0"; cp -a "$H/site" "$W/before0"; : > "$W/fails_flush"; chain; rm -f "$W/fails_flush"
chk "one that cannot be written to the disk stops it with nothing changed" "$rc|$(diff -r "$W/before0" "$H/site" && echo same)|$(left_behind)" "1|same|0"
live_site; earlier; rm -rf "${W:?}/before0"; cp -a "$H/site" "$W/before0"; : > "$W/plants"; chain; rm -f "$W/plants"
chk "a folder put under its name stops it with nothing changed" "$rc|$(diff -r "$W/before0" "$H/site" && echo same)|$(ls -A "$(held)")" "1|same|"; rmdir "$(held)"
live_site; earlier; echo TERM > "$W/outlives_by"; echo "@(tar --incremental*|$PUT_BACK)" > "$W/outlives_web"; chain_stopped; outlived
chk "one stopped twice, the second time on its way out, clears up all the same" "$rc|$(kept)|$(left_behind)" "143|./plugin/earlier/e.php |0"
live_site; mkdir -p "$H/site/uploads/restored_packages/plugin"; : > "$W/made"; chain
chk "where nothing waits nothing is held" "$rc|$(held)|$(kept)" "0||$KEPT"

live_site 0.8.99; cp -a "$H/site" "$W/before"; chain
chk "a backup of a newer release is refused with nothing changed" "$rc|$(grep -c 'was taken on Joinery 0.8.100 and this server runs 0.8.99' "$W/said")|$(diff -r "$W/before" "$H/site" && echo same)" "1|1|same"
live_site; : > "$W/fails_judge"; chain
chk "a judge that cannot answer stops it with nothing changed" "$rc|$(ls -A "$H/site/uploads")|$(steps)" "1||restored_packages --judge DIR by root,"
live_site; printf 'keep\tplugin\t../../config\n' > "$W/judge_odd"; cp "$W/judge_says" "$W/judge_good"; cp "$W/judge_odd" "$W/judge_says"; chain
chk "a name that is no package's stops it too" "$rc|$(ls -A "$H/site/uploads")" "1|"
cp "$W/judge_good" "$W/judge_says"

live_site; rm -rf "${H:?}/site/public_html" "$H/site/config"; chain
chk "no site here: it says to install first, or --with-code, and writes nothing" "$rc|$(grep -c 'Install the site first' "$W/said")|$(grep -c -- '--with-code' "$W/said")|$(ls -A "$H/site/uploads")" "1|1|1|"

with_code() { echo "$rc|$(cat "$H/site/public_html/index.php")|$(cat "$H/site/config/planted.php")|$(cat "$H/site/config/Globalvars_site.php")|$([ -e "$H/site/public_html/newer.php" ] && echo newer)|$(kept)|$(steps)"; }
TAKEN="0|the backup's|the backup's|the server's|||database,reconcile,"
live_site; chain --with-code
chk "--with-code takes the backup's code and config/, and keeps this machine's own" "$(with_code)" "$TAKEN"
live_site; echo "quiet copy" > "$W/states/site/state"; chain
chk "so does a dormant copy of another site, asked with the same words" "$(with_code)" "$TAKEN"
live_site; echo "quiet switchover" > "$W/states/site/state"; was="$(code_of)"; chain
chk "a site that is quiet for another reason is no copy" "$rc|$([ "$(code_of)" = "$was" ] && echo same)" "0|same"
rm -f "$W/states/site/state"
live_site; was="$(code_of)"; chain --target-dir "$H/../html/site"
chk "a --target-dir that is the site's own folder is a restore over the site" "$rc|$([ "$(code_of)" = "$was" ] && echo same)|$(steps)" "0|same|$WHOLE"
mkdir -p "$W/else"; live_site; as_root "${CHAIN[@]}" --target-dir "$W/else/site" --skip-database > "$W/said" 2>&1; rc=$?
chk "a rehearsal elsewhere takes everything and asks no judge" "$rc|$(cat "$W/else/site/public_html/index.php" "$W/else/site/config/planted.php" "$W/else/site/extra/e" | sort -u)|$(steps)" "0|the backup's|"

else
echo "== restore_project.sh =="
A="$W/whole/site-20260101_000000"
mkdir -p "$A" "$W/backups"; cp -a "$B" "$A/project_files"; echo dump > "$A/site.sql"
tar -C "$W/whole" -czf "$W/backups/site.tar.gz" site-20260101_000000
project() { as_root bash "$T/sysadmin_tools/restore_project.sh" site "$W/backups/site.tar.gz" --domain x.example "$@" > "$W/said" 2>&1; rc=$?; }

live_site; was="$(code_of)"; echo "newer" > "$H/site/uploads/newer.jpg"; project --force
chk "a whole-site archive brings back the data, and the code and config/ stay" "$rc|$([ "$(code_of)" = "$was" ] && echo same)|$(cat "$H/site/uploads/a/f" "$H/site/uploads/newer.jpg" | tr '\n' ' ')|$(kept)" "0|same|the backup's newer |$KEPT"
chk "the same steps, the database first" "$(steps)" "$WHOLE"
live_site; : > "$W/fails_update_database"; project --force
chk "a database that cannot be brought up is a failed restore, and the site is reconciled all the same" "$rc|$(grep -c 'RESTORE COMPLETE' "$W/said")|$(grep -c 'finish_restore.sh site plugin:forked$' "$W/said")|$(steps | grep -o 'reconcile,$')" "1|0|1|reconcile,"
live_site; mkdir -p "$H/site/uploads/restored_packages/plugin/earlier"; echo e > "$H/site/uploads/restored_packages/plugin/earlier/e.php"; project --force
chk "what an earlier restore kept still waits" "$rc|$(kept)" "0|./plugin/earlier/e.php $KEPT"
# The database is loaded first, so a failure after it still leaves a site that is brought up.
NO_WAY="restored_packages --judge DIR by root,database,update_database --upgrade by web,restored_packages --hold by web,fetch,restored_packages --say by web,reconcile,"
failed_files() { echo "$rc|$(grep -c 'RESTORE COMPLETE' "$W/said")|$(grep -c 'not all of the uploaded files are' "$W/said")|$(steps)"; }
live_site; earlier; echo 'tar -xf -' > "$W/fails_web_after"; project --force
chk "uploads that fail are a failed restore, and the site is brought up; no copy makes way for a fork that is not kept" "$(failed_files)" "1|0|1|$NO_WAY"
chk "what an earlier restore kept is where it was" "$(kept)|$(left_behind)" "./plugin/earlier/e.php |0"
live_site; earlier; echo TERM > "$W/outlives_by"; echo "@(tar -xf -|$PUT_BACK)" > "$W/outlives_web"
as_root bash -c 'echo $$ > "$1/pid"; shift; exec "$@"' _ "$W" bash "$T/sysadmin_tools/restore_project.sh" site "$W/backups/site.tar.gz" --domain x.example --force > "$W/said" 2>&1; rc=$?; outlived
chk "one stopped twice while the uploads are replaced puts it back and clears up" "$rc|$(kept)|$(left_behind)" "143|./plugin/earlier/e.php |0"
live_site; echo 'tar -C uploads/restored_packages/*' > "$W/fails_web"; project --force
chk "so are packages that cannot be kept" "$(failed_files)" "1|0|1|$NO_WAY"
live_site; : > "$W/fails_permissions"; project --force
chk "one that fails once they are kept: Joinery's copy makes way" "$(failed_files)|$(kept)" "1|0|1|$WHOLE|$KEPT"
live_site; echo 'tar -xf -' > "$W/fails_web_after"; : > "$W/fails_update_database"; project --force
chk "both at once: both are said" "$rc|$(grep -c 'not all of the uploaded files are' "$W/said")|$(grep -c 'run the finish_restore.sh command above' "$W/said")" "1|1|1"
live_site; echo 'tar -xf -' > "$W/fails_web_after"; rm -f "$W/whole/site-20260101_000000/site.sql"; touch "$W/whole/site-20260101_000000/NO_DATABASE.txt"; tar -C "$W/whole" -czf "$W/backups/files.tar.gz" site-20260101_000000
as_root bash "$T/sysadmin_tools/restore_project.sh" site "$W/backups/files.tar.gz" --domain x.example --force > "$W/said" 2>&1; rc=$?
chk "with no database loaded there is nothing to bring up" "$rc|$(steps)" "1|restored_packages --judge DIR by root,"
live_site 0.8.99; was="$(code_of)"; project --force
chk "a backup of a newer release is refused before the database" "$rc|$(steps)|$(ls -A "$H/site/uploads")" "1||"
live_site; project --dry-run
chk "a dry run asks the judge and changes nothing" "$rc|$(steps)|$(ls -A "$H/site/uploads")" "0|restored_packages --judge DIR by root,|"
live_site; project --force --skip-files
chk "the database alone: no package is kept or makes way, and it is brought up" "$rc|$(kept)|$(steps)" "0||database,update_database --upgrade by web,restored_packages --hold by web,fetch,restored_packages --say by web,reconcile,"
live_site; project --force --with-code
chk "--with-code takes the code too" "$rc|$(cat "$H/site/public_html/index.php")|$(cat "$H/site/config/Globalvars_site.php")|$(kept)" "0|the backup's|the server's|"
live_site; echo "quiet copy" > "$W/states/site/state"; project --force
chk "and so does a dormant copy" "$rc|$(cat "$H/site/public_html/index.php")" "0|the backup's"
fi
echo done
