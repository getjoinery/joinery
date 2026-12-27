#!/bin/bash
# @joinery-test
# name: follow_main
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# slow: true
# covers: [maintenance_scripts/dev_tools/follow_main.sh, maintenance_scripts/install_tools/_site_db.sh, maintenance_scripts/install_tools/_config_value.php, public_html/includes/ReleaseCommit.php]
#
# follow_main.sh (dev's every-minute pull of main) run against a scratch clone
# through FOLLOW_MAIN_REPO: a file whose mode alone differs from git is the
# host converger's doing and does not stop the pull; an edited file or an
# untracked one does, and says so; the files a stopped publish left are put back. A changed composer.lock installs its
# libraries, and an update_database that failed runs again once they are in.
# A checkout something else moved (a publish catching up) gets the update_database
# its commits owe. What a pull declares is added to the database before it. A plugin main dropped leaves no folder of release files behind.
# While the site's database cannot be asked nothing is pulled, and the log says why.
#
# @version 1.7 - nothing moves, and the log says why, while the site's database cannot be asked
# @version 1.6 - a stopped publish's files are put back before the pull
# @version 1.5 - new tables and columns are added from the new tree before the pull
# @version 1.4 - a publish under way holds the pull through the stand-in; a process on the box named like one does not
# @version 1.3 - a dropped plugin's release files and empty folder are cleared; a kept one is untouched
# @version 1.2 - a checkout something else moved, plugin migrations and task declarations
# @version 1.1 - the library install and the update_database retry

set -u
SITE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$SITE_ROOT/maintenance_scripts/dev_tools/follow_main.sh"
T=$(mktemp -d)
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

g() { git -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false "$@"; }

g init -q -b main "$T/work"
mkdir -p "$T/work/maintenance_scripts"
printf 'echo one\n' > "$T/work/maintenance_scripts/a.sh"
chmod 644 "$T/work/maintenance_scripts/a.sh"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m one
g clone -q --bare "$T/work" "$T/origin.git"
g -C "$T/work" remote add origin "$T/origin.git"
g clone -q "$T/origin.git" "$T/dev"

ahead() {
    printf '%s\n' "$1" > "$T/work/maintenance_scripts/b.txt"
    g -C "$T/work" add -A && g -C "$T/work" commit -q -m "$1" && g -C "$T/work" push -q origin main
}
# Stand-ins for composer and update_database: each logs its call; composer
# fails while $T/composer_fails exists, update_database while $T/db_fails does.
mkdir -p "$T/bin"
cat > "$T/bin/composer" <<EOS
#!/bin/bash
echo "composer \$*" >> "$T/calls"
[ ! -e "$T/composer_fails" ]
EOS
cat > "$T/bin/update_db" <<EOS
#!/bin/bash
echo "update_db \$*" >> "$T/calls"
[ ! -e "$T/db_fails" ]
EOS
# The step before the pull: says what the laid-out tree holds and where the checkout still is.
cat > "$T/bin/schema_ahead" <<EOS
#!/bin/bash
echo "schema_ahead \$(cat "\$1/public_html/data/things_class.php" 2>/dev/null) while at \$(git -C "$T/dev" log -1 --format=%s)" >> "$T/calls"
echo "\$1" > "$T/stage_was"
echo "one column"
EOS
chmod 755 "$T/bin/composer" "$T/bin/update_db" "$T/bin/schema_ahead"
run() { HOME="$T/home" FOLLOW_MAIN_REPO="$T/dev" FOLLOW_MAIN_AGENT_REPO="${AGENT_DEV:-}" FOLLOW_MAIN_PUBLISH_BUILDING="$T/publishing" \
    FOLLOW_MAIN_COMPOSER="$T/bin/composer" FOLLOW_MAIN_UPDATE_DB="$T/bin/update_db" \
    FOLLOW_MAIN_SCHEMA_AHEAD="${AHEAD:-}" bash "$SCRIPT" 2>&1; }
calls() { grep -c "^$1" "$T/calls" 2>/dev/null || true; }
mkdir -p "$T/home"

echo "== A mode the converger set is not a local edit =="
ahead two
chmod 755 "$T/dev/maintenance_scripts/a.sh"
out="$(run)"
chk "a script at 755 where git says 644 is pulled over" "$(g -C "$T/dev" log -1 --format=%s)" "two"
chk "and the run says where it is" "$(grep -c 'follow_main: at ' <<<"$out")" "1"

echo "== A publish under way holds the pull; nothing on this box counts as one =="
ahead twoandahalf
touch "$T/publishing"
out="$(run)"
chk "while a publish builds, nothing is pulled and nothing is said" "$(g -C "$T/dev" log -1 --format=%s)/${out:-quiet}" "two/quiet"
rm -f "$T/publishing"
# A command line naming the publish script, as any other test or editor on the box may have.
bash -c 'exec -a "php publish_upgrade.php" sleep 30' & NAMED=$!
out="$(run)"
kill "$NAMED" 2>/dev/null; wait "$NAMED" 2>/dev/null
chk "a process elsewhere on the box named like a publish does not hold a scratch clone" "$(g -C "$T/dev" log -1 --format=%s)" "twoandahalf"
chk "the scratch run reads no database of this box" "$(grep -c 'if \[ -n "${FOLLOW_MAIN_REPO:-}" \]; then' "$SCRIPT")/$(grep -c '\[ -z "${FOLLOW_MAIN_REPO:-}" \] || return 0' "$SCRIPT")" "2/1"

echo "== An edit or an untracked file still stops it =="
ahead three
echo 'echo edited' >> "$T/dev/maintenance_scripts/a.sh"
out="$(run)"
chk "an edited file stops the pull, saying so" "$(g -C "$T/dev" log -1 --format=%s)/$(grep -c 'NOT pulled' <<<"$out")" "twoandahalf/1"
g -C "$T/dev" checkout -q -- maintenance_scripts/a.sh
touch "$T/dev/stray.txt"
out="$(run)"
chk "an untracked file stops the pull, saying so" "$(g -C "$T/dev" log -1 --format=%s)/$(grep -c 'NOT pulled' <<<"$out")" "twoandahalf/1"
rm "$T/dev/stray.txt"
out="$(run)"
chk "with both gone it pulls" "$(g -C "$T/dev" log -1 --format=%s)" "three"

echo "== What a publish that stopped part way left is put back, and the pull goes on =="
mkdir -p "$T/work/public_html"; echo 0.8.1 > "$T/work/public_html/VERSION"
ahead version1; run >/dev/null
echo 0.8.2 > "$T/dev/public_html/VERSION"
ahead version2
touch "$T/publishing"
out="$(run)"
chk "a running publish keeps what it wrote, unsaid" "$(cat "$T/dev/public_html/VERSION")/${out:-quiet}" "0.8.2/quiet"
rm -f "$T/publishing"
echo 'echo edited' >> "$T/dev/maintenance_scripts/a.sh"
out="$(run)"
chk "beside somebody's edit nothing is put back, and nothing is pulled" "$(cat "$T/dev/public_html/VERSION")/$(g -C "$T/dev" log -1 --format=%s)/$(grep -c 'NOT pulled' <<<"$out")" "0.8.2/version1/1"
g -C "$T/dev" checkout -q -- maintenance_scripts/a.sh
out="$(run)"
chk "with only the publish's own file changed it is put back, named, and main is pulled" "$(cat "$T/dev/public_html/VERSION")/$(g -C "$T/dev" log -1 --format=%s)/$(grep -c 'put back what a publish that stopped part way left: public_html/VERSION$' <<<"$out")" "0.8.1/version2/1"

echo "== The agent source follows its own main =="
g init -q -b main "$T/awork"
printf 'package main\n' > "$T/awork/main.go"
g -C "$T/awork" add -A && g -C "$T/awork" commit -q -m a1
g clone -q --bare "$T/awork" "$T/aorigin.git"
g -C "$T/awork" remote add origin "$T/aorigin.git"
g clone -q "$T/aorigin.git" "$T/adev"
printf 'package main // 2\n' > "$T/awork/main.go"
g -C "$T/awork" add -A && g -C "$T/awork" commit -q -m a2 && g -C "$T/awork" push -q origin main
out="$(run)"
chk "with no agent checkout named, a scratch run leaves agents alone" "$(g -C "$T/adev" log -1 --format=%s)" "a1"
AGENT_DEV="$T/adev"
out="$(run)"
chk "the agent checkout is fast-forwarded to its origin" "$(g -C "$T/adev" log -1 --format=%s)" "a2"
chk "and the run says so" "$(grep -c 'follow_main: agent: at ' <<<"$out")" "1"
printf 'package main // 3\n' > "$T/awork/main.go"
g -C "$T/awork" add -A && g -C "$T/awork" commit -q -m a3 && g -C "$T/awork" push -q origin main
echo '// edited' >> "$T/adev/main.go"
ahead four
out="$(run)"
chk "an edited agent checkout is not pulled, and says so" "$(g -C "$T/adev" log -1 --format=%s)/$(grep -c 'agent: NOT pulled' <<<"$out")" "a2/1"
chk "and the site's own pull goes on regardless" "$(g -C "$T/dev" log -1 --format=%s)" "four"
AGENT_DEV=""

echo "== A changed lock file installs its libraries; a failed update_database runs again =="
mkdir -p "$T/work/public_html"
echo '{"v":1}' > "$T/work/public_html/composer.lock"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m lock1 && g -C "$T/work" push -q origin main
rm -f "$T/calls"
out="$(run)"
chk "the first pull with a lock file installs it" "$(calls composer)" "1"
chk "with no install on record, update_database runs once after it" "$(calls update_db)" "1"
out="$(run)"
chk "an unchanged lock file installs nothing" "$(calls composer)/$(calls update_db)" "1/1"
echo '{"v":2}' > "$T/work/public_html/composer.lock"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m lock2 && g -C "$T/work" push -q origin main
touch "$T/composer_fails"
out="$(run)"
chk "a failed install says so, and update_database waits for it" "$(calls composer)/$(calls update_db)/$(grep -c 'composer install FAILED' <<<"$out")" "2/1/1"
rm "$T/composer_fails"
out="$(run)"
chk "the next run, with nothing to pull, installs and then runs update_database" "$(calls composer)/$(calls update_db)" "3/2"
out="$(run)"
chk "and then rests" "$(calls composer)/$(calls update_db)/${out:-quiet}" "3/2/quiet"
mkdir -p "$T/work/public_html/data"
echo '<?php' > "$T/work/public_html/data/x_class.php"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m dataclass && g -C "$T/work" push -q origin main
touch "$T/db_fails"
out="$(run)"
chk "a data class pull runs update_database, which fails, saying so" "$(calls update_db)/$(grep -c 'update_database FAILED' <<<"$out")" "3/1"
rm "$T/db_fails"
ahead five
out="$(run)"
chk "the next pull runs it again though it touched no data class" "$(calls update_db)/$(grep -c 'update_database ran' <<<"$out")" "4/1"
ahead six
out="$(run)"
chk "after a success a plain pull leaves it alone" "$(calls update_db)" "4"

echo "== A checkout moved by something else still gets its update_database =="
# A publish that catches up with main pulls for itself; this script then has
# nothing to pull and must still see what arrived.
echo '<?php // 2' > "$T/work/public_html/data/x_class.php"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m dataclass2 && g -C "$T/work" push -q origin main
g -C "$T/dev" pull -q --ff-only origin main
out="$(run)"
chk "a data class that arrived without a pull from here runs it, saying so" "$(calls update_db)/$(grep -c 'update_database has not run for it' <<<"$out")/$(grep -c 'update_database ran' <<<"$out")" "5/1/1"
out="$(run)"
chk "and once only" "$(calls update_db)/${out:-quiet}" "5/quiet"
ahead seven
g -C "$T/dev" pull -q --ff-only origin main
out="$(run)"
chk "a move that touched nothing it applies owes no run" "$(calls update_db)/${out:-quiet}" "5/quiet"
mkdir -p "$T/work/public_html/plugins/p/migrations" "$T/work/public_html/plugins/p/tasks"
echo '<?php' > "$T/work/public_html/plugins/p/migrations/migrations.php"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m pluginmigration && g -C "$T/work" push -q origin main
out="$(run)"
chk "a plugin's migration file runs it" "$(calls update_db)" "6"
echo '{}' > "$T/work/public_html/plugins/p/tasks/T.json"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m plugintask && g -C "$T/work" push -q origin main
out="$(run)"
chk "a scheduled task's declaration runs it" "$(calls update_db)" "7"

echo "== New tables and columns are added before the pull =="
mkdir -p "$T/work/public_html/data"
echo 'v1' > "$T/work/public_html/data/things_class.php"
g -C "$T/work" add -A && g -C "$T/work" commit -q -m model1 && g -C "$T/work" push -q origin main
rm -f "$T/calls"
was="$(g -C "$T/dev" log -1 --format=%s)"
AHEAD="$T/bin/schema_ahead"
out="$(run)"
chk "the new model is read from the new tree while the old one is checked out" "$(head -1 "$T/calls")" "schema_ahead v1 while at $was"
chk "then the pull, and update_database after it" "$(g -C "$T/dev" log -1 --format=%s)/$(sed -n 2p "$T/calls")" "model1/update_db --upgrade"
chk "the run says what was added, and leaves no copy behind" "$(grep -c 'before the pull: one column' <<<"$out")/$([ -e "$(cat "$T/stage_was")" ] && echo there || echo gone)" "1/gone"
ahead nomodel
rm -f "$T/calls"
out="$(run)"
chk "a pull that declares nothing adds nothing" "$(cat "$T/calls" 2>/dev/null)/$(g -C "$T/dev" log -1 --format=%s)" "/nomodel"
AHEAD=""

echo "== A plugin main dropped leaves no folder of release files =="
# A publish writes these into every plugin folder, and git ignores them, so a
# pull that drops the plugin used to leave a folder holding only them.
printf 'RELEASE_MANIFEST\nRELEASE_MANIFEST.sig\nRELEASE_STATEMENT\n*.log\n' > "$T/work/.gitignore"
for p in gone gone2 kept; do
    mkdir -p "$T/work/public_html/plugins/$p"
    echo '{}' > "$T/work/public_html/plugins/$p/plugin.json"
done
g -C "$T/work" add -A && g -C "$T/work" commit -q -m threeplugins && g -C "$T/work" push -q origin main
out="$(run)"
for p in gone gone2 kept; do
    for f in RELEASE_MANIFEST RELEASE_MANIFEST.sig RELEASE_STATEMENT; do echo x > "$T/dev/public_html/plugins/$p/$f"; done
done
mkdir -p "$T/dev/public_html/plugins/gone/sub"
echo x > "$T/dev/public_html/plugins/gone2/debug.log"
out="$(run)"
chk "a plugin main still has is left alone, release files and all" "$(ls "$T/dev/public_html/plugins/kept" | wc -l)/${out:-quiet}" "4/quiet"
g -C "$T/work" rm -q -r public_html/plugins/gone public_html/plugins/gone2
g -C "$T/work" commit -q -m dropped && g -C "$T/work" push -q origin main
out="$(run)"
chk "the dropped plugin's folder is gone, said once" "$([ -e "$T/dev/public_html/plugins/gone" ] && echo there || echo gone)/$(grep -c 'plugins/gone is no longer in main: removed the release files' <<<"$out")" "gone/1"
chk "one holding anything else keeps that, named" "$(ls -A "$T/dev/public_html/plugins/gone2")/$(grep -c 'plugins/gone2 is no longer in main: removed its release files; kept the folder, which still holds debug.log' <<<"$out")" "debug.log/1"
chk "the kept plugin is untouched" "$(ls "$T/dev/public_html/plugins/kept" | wc -l)" "4"
out="$(run)"
chk "and the next run says nothing" "${out:-quiet}" "quiet"

echo "== A site whose database cannot be asked =="
# The script as a site runs it, from its own tree and without FOLLOW_MAIN_REPO:
# a clone holding the real script and the two files it asks the database with.
mkdir -p "$T/work/maintenance_scripts/dev_tools" "$T/work/maintenance_scripts/install_tools"
cp "$SCRIPT" "$T/work/maintenance_scripts/dev_tools/"
cp "$SITE_ROOT/maintenance_scripts/install_tools/_site_db.sh" "$SITE_ROOT/maintenance_scripts/install_tools/_config_value.php" "$T/work/maintenance_scripts/install_tools/"
printf '/config/\n' >> "$T/work/.gitignore"
ahead site
g clone -q "$T/origin.git" "$T/site"
mkdir -p "$T/site/config" "$T/home2/.cache"
g init -q -b main "$T/agent_work" && g -C "$T/agent_work" commit -q --allow-empty -m a1
g clone -q --bare "$T/agent_work" "$T/agent.git" && g clone -q "$T/agent.git" "$T/agent_dev"
g -C "$T/agent_work" commit -q --allow-empty -m a2 && g -C "$T/agent_work" push -q "$T/agent.git" main
mkdir -p "$T/work/public_html/data" && echo "<?php // newer" > "$T/work/public_html/data/newer_class.php"   # what update_database applies
ahead newer
site_run() { HOME="$T/home2" PATH="${ANSWERS:+$T/dbbin:}$PATH" FOLLOW_MAIN_REPO='' FOLLOW_MAIN_AGENT_REPO="$T/agent_dev" FOLLOW_MAIN_COMPOSER="$T/bin/composer" \
    FOLLOW_MAIN_UPDATE_DB="$T/bin/update_db" bash "$T/site/maintenance_scripts/dev_tools/follow_main.sh" 2>&1; }
at() { echo "$(g -C "$T/site" log -1 --format=%s)/$(g -C "$T/agent_dev" log -1 --format=%s)"; }
out="$(site_run)"
chk "with no config it can read, neither the site nor the agent source moves" "$(at)" "site/a1"
chk "and each says which file and which account" "$(grep -cE "follow_main: (agent: )?NOT pulled [0-9a-f]+: $(id -un) cannot read $T/site/config/Globalvars_site.php" <<<"$out")/$(wc -l <<<"$out")" "2/2"
echo '<?php' > "$T/site/config/Globalvars_site.php"
out="$(site_run)"
chk "a config that names no database is said to be the reason" "$(at)/$(grep -cE "NOT pulled [0-9a-f]+: $T/site/config/Globalvars_site.php names no database and user" <<<"$out")/$(wc -l <<<"$out")" "site/a1/2/2"
cat > "$T/site/config/Globalvars_site.php" <<'EOS'
<?php
$this->settings['dbname'] = 'follow_main_gate_none';
$this->settings['dbusername'] = 'follow_main_gate_none';
$this->settings['dbpassword'] = 'none';
EOS
before="$(calls update_db)"
out="$(site_run)"
chk "with a database that does not answer, nothing moves either" "$(at)" "site/a1"
chk "and each says so" "$(grep -cE "follow_main: (agent: )?NOT pulled [0-9a-f]+: the site's database does not answer" <<<"$out")/$(wc -l <<<"$out")" "2/2"
# A psql that answers, and a pgrep that sees no publish: this box may be running one.
mkdir -p "$T/dbbin"
cat > "$T/dbbin/psql" <<EOS
#!/bin/bash
case "\$*" in
    *"SELECT 1"*) echo "WARNING:  said beside the answer" >&2; echo 1 ;;
    *count*) cat "$T/publishes" ;;
    *) while read -r l; do case "\$l" in *held*) echo held ;; esac; done ;;
esac
EOS
printf '#!/bin/bash\nexit 1\n' > "$T/dbbin/pgrep"
chmod 755 "$T/dbbin/psql" "$T/dbbin/pgrep"
echo 1 > "$T/publishes"
out="$(ANSWERS=1 site_run)"
chk "a database that answers with a publish building holds both, silently" "$(at)/${out:-quiet}" "site/a1/quiet"
echo 0 > "$T/publishes"
out="$(ANSWERS=1 site_run)"
chk "a database that answers and no publish: both move, and update_database runs once" "$(at)/$(($(calls update_db) - before))/$(grep -c 'NOT ' <<<"$out")" "newer/a2/1/0"
out="$(ANSWERS=1 site_run)"
chk "and the next run says nothing" "$(($(calls update_db) - before))/${out:-quiet}" "1/quiet"
echo "<?php // newest" > "$T/work/public_html/data/newer_class.php"
ahead newest
before="$(calls update_db)"
g -C "$T/site" pull -q origin main
out="$(site_run)"
chk "an update_database that is owed waits, saying why" "$(($(calls update_db) - before))/$(grep -c "follow_main: update_database is owed and has not run: the site's database does not answer" <<<"$out")/$(wc -l <<<"$out")" "0/1/1"

echo "== A database that goes away while the task passes are being held =="
sed -n '/^hold_task_passes()/,/^}/p' "$SCRIPT" > "$T/hold.sh"
# The slow printf writes once the psql that ended at once is gone, which is what ended the script.
for psql in 'return 3' 'sleep 0.6; return 3' 'read -r _; return 3'; do
    out="$(timeout 20 bash -c "set -u; . '$T/hold.sh'; printf() { sleep 0.3; builtin printf \"\$@\"; }; say() { echo \"\$*\"; }; site_db() { $psql; }; hold_task_passes; echo \"on with \$?\"" 2>&1)"
    chk "the run goes on and says they are not held ($psql)" "$(tr '\n' '/' <<<"$out")" "scheduled-task passes NOT held for this run/on with 1/"
done
out="$(timeout 20 bash -c "set -u; . '$T/hold.sh'; say() { echo \"\$*\"; }; site_db() { sed -un 's/.*held.*/held/p'; }; hold_task_passes; echo \"on with \$?\"" 2>&1)"
chk "a database that answers holds them" "$out" "on with 0"

echo
echo "follow_main gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
