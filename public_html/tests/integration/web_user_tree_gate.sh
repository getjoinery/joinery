#!/bin/bash
# @joinery-test
# name: web_user_tree
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/_plugin_installers_start.sh, maintenance_scripts/install_tools/_site_init.sh, maintenance_scripts/install_tools/_site_start.sh, maintenance_scripts/install_tools/_tree_trust.sh, maintenance_scripts/install_tools/_site_engine.sh, maintenance_scripts/install_tools/Dockerfile.template, maintenance_scripts/sysadmin_tools/migrate_site_to_code_volumes.sh, maintenance_scripts/sysadmin_tools/virtualhost_update_script.sh, maintenance_scripts/sysadmin_tools/arm_ssl_retry.sh, public_html/utils/upgrade.php]
#
# A site whose code the web server's account owns, or can write to, holds
# whatever that account put in it. Root runs the installers, the queue and the
# helpers out of that code every minute, so on such a site it must run nothing:
# not one line, in any mode, from whichever copy of the runner was started, and
# not after giving the files back to their owner either. A person takes the code
# back (--take-tree-back) and even then nothing runs until they have said the
# release's own files are in it. Everything else that is about to run a file of
# such a tree as root asks first (--check-tree). Driven as an ordinary user: JOINERY_WEB_USER
# makes this account the fixture's web user. What only root can do (the changes
# of owner) is recorded by a stand-in here and done for real on a test box.

set -u
export JOINERY_PACKAGE_RUN=no
unset JOINERY_WEB_USER
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/install_tools"
RUNNER="$TOOLS/_plugin_installers_start.sh"
T=$(mktemp -d); chmod 755 "$T"
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0
ME="$(id -un)"

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

# A site whose helper and installers say that they ran, and the root copy of
# the runner outside it.
R="$T/www/site"; RT="$R/maintenance_scripts/install_tools"
( umask 022; mkdir -p "$R/public_html/plugins/one" "$R/public_html/utils" "$R/vendor/a" "$R/config" "$R/cache" "$R/uploads" "$RT" "$T/sbin" )
cp "$TOOLS"/*.sh "$RT/"; cp "$RUNNER" "$T/sbin/joinery-host-converger"
echo 0.8.391 > "$R/public_html/VERSION"; echo '<?php' > "$R/config/Globalvars_site.php"
echo '{"name":"one","host_installer":"install.sh","host_remover":"remove.sh"}' > "$R/public_html/plugins/one/plugin.json"
for f in "$R/public_html/plugins/one/install.sh" "$R/public_html/plugins/one/remove.sh" "$RT/install_agent.sh"; do
    printf '#!/bin/bash\necho ran-it >> "%s/ran"\n' "$T" > "$f"
done
printf '\necho read-it >> "%s/ran"\n' "$T" >> "$RT/_tree_trust.sh"
chmod -R go-w "$R"
ran() { [ -s "$T/ran" ] && echo ran || echo nothing; }
last() { cut -d' ' -f2 "$R/cache/host_converger.last" 2>/dev/null; }

echo "== the web user's tree: nothing of it is read or run, in any mode =="
out="$(bash "$T/sbin/joinery-host-converger" --only=install_agent.sh --site-root="$R" 2>&1)"
chk "the fixture's installer does run when the code is not the web user's" "$(grep -c ran-it "$T/ran")" "1"
export JOINERY_WEB_USER="$ME"
for how in "sbin: 0" "sbin:--when-changed 0" "sbin:--only=install_agent.sh 1" "sbin:--only-plugin=one 1" "sbin:--remove-site 2" "tree: 0"; do
    copy="${how%%:*}"; mode="${how#*:}"; want="${mode##* }"; mode="${mode% *}"
    script="$T/sbin/joinery-host-converger"; [ "$copy" = tree ] && script="$RT/_plugin_installers_start.sh"
    rm -f "$T/ran" "$R/cache/host_converger.last"; echo old > "$R/cache/host_converger.stamp"
    out="$(bash "$script" ${mode:+"$mode"} --site-root="$R" 2>&1)"; rc=$?
    chk "${copy}'s copy, ${mode:-a full run}: exit $want, and nothing of the tree ran" "$rc|$(ran)" "$want|nothing"
    chk "  the last run and the admin notice say so, and no stamp is left" \
        "$(last)|$(grep -cE '^[0-9]{10}$' "$R/cache/permissions_failed")|$([ -e "$R/cache/host_converger.stamp" ] && echo stamp || echo none)" "permissions-failed|1|none"
    if [ "$mode" = --remove-site ]; then
        chk "  the removal is given its reason" "$(grep -c '^plugin removers: site: .*refused, nothing ran$' <<< "$out")" "1"
    else
        chk "  and the log says why and what to do" "$(grep -c "^permissions: site: the web server's account can change its code: .*--take-tree-back site" <<< "$out")" "1"
    fi
done
echo 1700000000 > "$R/cache/permissions_failed"; bash "$T/sbin/joinery-host-converger" --site-root="$R" > /dev/null 2>&1
chk "the next refusal keeps when it began" "$(cat "$R/cache/permissions_failed")" "1700000000"
unset JOINERY_WEB_USER; rm -f "$R/cache/permissions_failed"

echo "== what counts as the web user's to change =="
sed -n '/^# --- Whose the tree is/,/^if \[\[ "\${TAKE_BACK}" == "1" \]\]; then$/p' "$RUNNER" | sed '$d' > "$T/whose.sh"
chk "the question is asked by one function" "$(grep -c '^tree_refusal() {$' "$T/whose.sh")" "1"
MACHINE=0; SITE_ROOT="$R"; SITENAME=site; PUBLIC_HTML="$R/public_html"; CONFIG_FILE="$R/config/Globalvars_site.php"
STATE_DIR="$T/state"; TREE_HOLD_FILE="$STATE_DIR/tree_taken_back"; mkdir -p "$STATE_DIR"
. "$T/whose.sh"
says() { [ -z "$(tree_refusal)" ] && echo runs || echo refused; }
chk "a tree nobody else can write runs" "$(says)" "runs"
mkdir -p "$R/public_html/plugins/deep/er"; touch "$R/public_html/plugins/deep/er/x.php"
for f in . public_html vendor maintenance_scripts maintenance_scripts/install_tools config config/Globalvars_site.php \
         maintenance_scripts/install_tools/_tree_trust.sh public_html/plugins/deep public_html/plugins/deep/er/x.php .. ; do
    was="$(stat -c %a "$R/$f")"; chmod o+w "$R/$f"; now="$(says)"; chmod "$was" "$R/$f"
    chk "everybody may write ${f/#./the site root or above: .}: refused" "$now" "refused"
done
chmod g+w "$R/public_html"; now="$(says)"
chk "its owner's own group may write (a developer's umask): runs" "$now" "runs"
OTHER="$(id -Gn | tr ' ' '\n' | grep -vx "$(id -gn)" | grep -vx root | head -1)"
if [ -n "$OTHER" ] && chgrp "$OTHER" "$R/public_html" 2>/dev/null; then
    now="$(says)"; chgrp "$(id -gn)" "$R/public_html"
    chk "another group may: refused" "$now" "refused"
else
    echo "  SKIP: this account is in one group"
fi
chmod g-w "$R/public_html"
ln -s /nonexistent "$RT/_planted.sh"; now="$(says)"
chk "a link beside the scripts is no writable file by its own mode" "$now" "runs"
WEB_UID="$(id -u)"; chmod 755 "$R"
chk "the web user's own: refused" "$(says)" "refused"
WEB_UID=33; rm -f "$RT/_planted.sh"
: > "$TREE_HOLD_FILE"
chk "a tree taken back and not settled: refused, however it looks" "$(says)" "refused"
rm -f "$TREE_HOLD_FILE"
chmod 000 "$R/public_html/plugins/deep"; out="$(tree_refusal)"; chmod 755 "$R/public_html/plugins/deep"
chk "a look that could not be finished: refused, and it says that" "$(grep -c '^its code could not be looked at (.*plugins/deep' <<< "$out")" "1"
MACHINE=1; chmod o+w "$R"; chk "a machine's bundle has no web user" "$(says)" "runs"; MACHINE=0; chmod o-w "$R"

echo "== taking it back =="
out="$(bash "$T/sbin/joinery-host-converger" --take-tree-back --site-root="$R" 2>&1)"; rc=$?
chk "it names a site, and stands alone" "$rc" "2"
( cd "$T" && bash "$T/sbin/joinery-host-converger" --take-tree-back --when-changed site "$R" > /dev/null 2>&1 ); chk "  beside another mode it is refused" "$?" "2"
out="$(bash "$T/sbin/joinery-host-converger" --take-tree-back site "$R" 2>&1)"; rc=$?
chk "only root can" "$rc|$(grep -c 'run it as root' <<< "$out")|$([ -e "$TREE_HOLD_FILE" ] && echo hold || echo none)" "2|1|none"
# Root's tools, standing in: each change of owner is recorded, and whether the
# hold was there by then.
mkdir "$T/bin"
printf '#!/bin/bash\n[ "$1" = -u ] && [ $# = 1 ] && { echo 0; exit; }\nexec /usr/bin/id "$@"\n' > "$T/bin/id"
printf '#!/bin/bash\n[ -s "%s" ] || echo "NO HOLD YET" >> "%s/owners"\n[ "$1" = -h ] || echo "FOLLOWS A LINK" >> "%s/owners"\no="$2"; shift 2; for f; do echo "$o $f" >> "%s/owners"; done\n' "$TREE_HOLD_FILE" "$T" "$T" "$T" > "$T/bin/chown"
printf '#!/bin/bash\na=(); while [ $# -gt 0 ]; do case "$1" in -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; exec /usr/bin/install "${a[@]}"\n' > "$T/bin/install"
chmod 755 "$T/bin"/*
out="$( BASH_SOURCE_TEST=1; PATH="$T/bin:$PATH"; cp "$T/whose.sh" "$RT/_inside.sh"; . "$RT/_inside.sh"; WEB_UID=33; take_tree_back 2>&1; echo "rc=$?" )"
chk "the tree's own copy is refused: it is one of the files in question" "$(grep -c "one of the files in question - run root's own" <<< "$out")|$(grep -c '^rc=2$' <<< "$out")" "1|1"
rm -f "$RT/_inside.sh"
echo keep > "$T/victim"; chmod 600 "$T/victim"
ln -s "$T/victim" "$R/public_html/link.php"; ln -s "$T" "$R/vendor/out"
chmod 777 "$R" "$R/public_html" "$R/vendor/a"; chmod 666 "$R/public_html/VERSION" "$R/config/Globalvars_site.php"
echo x > "$R/config/db_admin.php"; chmod 600 "$R/config/db_admin.php"; echo x > "$R/RELEASE_MANIFEST"; chmod 666 "$R/RELEASE_MANIFEST"
out="$( PATH="$T/bin:$PATH"; WEB_UID="$(/usr/bin/id -u)"; take_tree_back 2>&1; echo "rc=$?" )"
chk "while something is still the web user's it says so, and the hold stays" "$(grep -c "still the web user's to change" <<< "$out")|$(grep -c '^rc=1$' <<< "$out")|$([ -s "$TREE_HOLD_FILE" ] && echo hold)" "1|1|hold"
chk "the web user's links go, and what they named is untouched" \
    "$(find "$R" -type l | wc -l)|$(grep -c 'removed the link' <<< "$out")|$(stat -c %a "$T/victim")|$(cat "$T/victim")" "0|2|600|keep"
rm -f "$T/owners" "$TREE_HOLD_FILE"
out="$( PATH="$T/bin:$PATH"; WEB_UID=33; take_tree_back 2>&1; echo "rc=$?" )"
chk "it finishes, and says that still nothing runs and which file ends that" "$(grep -c '^rc=0$' <<< "$out")|$(grep -c "still nothing of it runs as root" <<< "$out")|$(grep -c "then remove $TREE_HOLD_FILE\$" <<< "$out")" "1|1|1"
chk "the hold is there before the first change, and no link is followed" "$(grep -c 'NO HOLD\|FOLLOWS' "$T/owners")" "0"
chk "the site root first, then the code from the top down" "$(grep -n "^root:root $R\$" "$T/owners" | cut -d: -f1)|$(grep "^root:root $R/\(vendor\|public_html\)" "$T/owners" | awk -v R="$R" '{ d = $2; sub("/[^/]*$", "", d); if (d != R && !(d in seen)) bad++; seen[$2] = 1 } END { print bad + 0 }')" "1|0"
chk "the code, at a release's modes; config/ readable by the web server, and the database's own password file left alone" \
    "$(stat -c %a "$R" "$R/public_html" "$R/vendor/a" "$R/public_html/VERSION" "$RT/_site_init.sh" "$R/RELEASE_MANIFEST" "$R/config" "$R/config/Globalvars_site.php" "$R/config/db_admin.php" | paste -sd ' ')|$(grep -c db_admin "$T/owners")" \
    "755 755 755 644 755 644 750 640 600|0"
chk "nothing of the site's data is touched" "$(grep -c "$R/\(uploads\|cache\)" "$T/owners")" "0"
chk "and the next run still refuses" "$(says)" "refused"
rm -f "$TREE_HOLD_FILE"; chk "until the hold is removed" "$(says)" "runs"

echo "== the folders above a site =="
rm -f "$T/owners"; echo 1 > "$TREE_HOLD_FILE"
( PATH="$T/bin:$PATH"; WEB_UID="$(/usr/bin/id -u)"; hold_folders_above ) > "$T/above" 2>&1
chk "root takes back each one the web user owns, the outermost first" "$(grep -F " $T" "$T/owners" | paste -sd ' ')" "root:root $T root:root $T/www"
rm -f "$TREE_HOLD_FILE" "$T/owners"
( PATH="$T/bin:$PATH"; WEB_UID=33; hold_folders_above )
chk "and leaves the rest, a sticky /tmp among them" "$([ -e "$T/owners" ] && cat "$T/owners" || echo none)" "none"

echo "== nothing shipped gives the web user the code =="
gives() {
    sed -e '/^[[:space:]]*#/d' -e ':a' -e '/\\$/N; s/\\\n//; ta' "$@" | grep -oE 'chown [^|;&]*www-data:www-data[^|;&]*' \
        | grep -E '/(public_html|maintenance_scripts|vendor)"?([[:space:]]|$)|chown (-R )?www-data:www-data "?\$\{?([A-Z]+_)?SITE_(ROOT|DIR)\}?"?[[:space:]]*$'
}
printf 'chown -R www-data:www-data \\\n    "${S}/public_html" "${S}/x"\n  chown -R www-data:www-data "$SITE_ROOT"\n' > "$T/bad.sh"
chk "a script that did would be seen" "$(gives "$T/bad.sh" | wc -l)" "2"
# Only a script with the words in it can.
found="$(grep -rlZF --include='*.sh' 'www-data:www-data' "$ROOT/maintenance_scripts" "$ROOT"/public_html/plugins/*/provisioning 2>/dev/null | while IFS= read -r -d '' f; do gives "$f" | sed "s|^|${f##*/}: |"; done)"
chk "and none does" "$found" ""

echo "== the question, asked by what runs the tree as root =="
C="$T/sbin/joinery-host-converger"
state() { find "$T" -path "$T/bin" -prune -o -printf '%p %m %T@ %s\n' | sort | sha256sum; }
was="$(state)"; out="$(bash "$C" --check-tree site "$R" 2>&1)"; rc=$?
chk "root may run it: exit 0 and not a word" "$rc|$out" "0|"
chmod o+w "$R/public_html/plugins/deep"; now="$(state)"; out="$(bash "$C" --check-tree site "$R" 2>&1)"; rc=$?
chk "it may not: exit 1 and why" "$rc|$(grep -c "^site: the web server's account can change its code: $R/public_html/plugins/deep is " <<< "$out")" "1|1"
chk "  and asking changes nothing" "$(state)" "$now"
chmod o-w "$R/public_html/plugins/deep"
for with in "--when-changed site $R" "--take-tree-back site $R" "--machine" "--only=install_agent.sh site $R" ""; do
    bash "$C" --check-tree $with > /dev/null 2>&1; chk "beside '${with%% *}' it is a caller's mistake" "$?" "2"
done
# What asks: a root unit, the certificate retry, a host tool, an upgrade. The
# answerer is a stand-in at its place in the fixture.
ans() { printf '#!/bin/bash\n# case: --check-tree)\necho "$*" >> "%s/asked"\n%s\n' "$T" "$1" > "$T/answer"; rm -f "$T/asked"; }
moved() { sed "s#/usr/local/sbin/joinery-host-converger#$T/answer#g"; }
line="$( . "$TOOLS/_tree_trust.sh"; joinery_tree_condition "$R" )"
unit() { sh -c "$(moved <<< "$line" | sed "s/^ExecCondition=.*-c '\(.*\)'\$/\1/")" > /dev/null 2>&1; echo $?; }
chk "a unit of a site's tree carries the question; one of a bundle, which has no config, does not" \
    "$(grep -c '^ExecCondition=/bin/sh -c ' <<< "$line")|$( . "$TOOLS/_tree_trust.sh"; joinery_tree_condition "$T/sbin" )" "1|"
ans 'exit 0'; chk "  it runs where root may" "$(unit)|$(cat "$T/asked")" "0|--check-tree site $R"
ans 'exit 1'; chk "  and does not where root may not" "$(unit)" "1"
echo 'exit 0' > "$T/answer"; chk "  nor where root's copy is from before it could be asked" "$(unit)" "1"
chk "the two units that run a script of the core carry it" \
    "$(grep -c '^\${CONDITION}ExecStart=' "$ROOT/maintenance_scripts/sysadmin_tools/security_check.sh")|$(grep -c '^\${CONDITION}ExecStart=' "$TOOLS/site_refresh.sh")" "1|1"
# A plugin's own file: whether root may start a file of that plugin.
line="$( . "$TOOLS/_tree_trust.sh"; joinery_tree_condition "$R" server_manager )"
ans 'exit 0'; was="$(unit)"; sed -i 's/# case: .*/# case: --check-package=*)/' "$T/answer"
chk "the unit that runs a plugin's file asks about the plugin, and not of a copy from before that could be asked" "$was|$(unit)|$(cat "$T/asked")" "1|0|--check-package=server_manager site $R"
ans 'exit 1'; sed -i 's/# case: .*/# case: --check-package=*)/' "$T/answer"; chk "  and does not run where the answer is no" "$(unit)" "1"
chk "  the package fix runner's is such a one" "$(grep -c '^\${PFA_CONDITION}ExecStart=\${PFA_PHP} \${PACKAGE_FIX_AUTO}$' "$ROOT/maintenance_scripts/sysadmin_tools/security_check.sh")|$(grep -c 'joinery_tree_condition .* server_manager)"$' "$ROOT/maintenance_scripts/sysadmin_tools/security_check.sh")" "1|1"
ST="$R/maintenance_scripts/sysadmin_tools"; mkdir -p "$ST" "$T/retry"
printf '#!/bin/bash\necho ran-ssl >> "%s/ran"\n' "$T" > "$ST/setup_ssl.sh"; printf 'echo ran-install >> "%s/ran"\nname_reaches_here() { return 1; }\n' "$T" > "$RT/install.sh"
echo "SETUP_SSL=$ST/setup_ssl.sh" > "$T/retry/a.test.conf"
sed -n "/<<'RETRY_EOF'\$/,/^RETRY_EOF\$/p" "$ROOT/maintenance_scripts/sysadmin_tools/arm_ssl_retry.sh" | sed '1d;$d' | moved | sed "s#/etc/joinery/ssl-retry#$T/retry#g" > "$T/retry.sh"
rm -f "$T/ran"; ans 'exit 0'; bash "$T/retry.sh" a.test > /dev/null 2>&1; chk "the certificate retry reads the site's installer where root may" "$(ran)|$(cat "$T/asked")" "ran|--check-tree site $R"
rm -f "$T/ran"; ans 'echo why; exit 1'; out="$(bash "$T/retry.sh" a.test 2>&1)"; chk "  and waits, saying why, where root may not" "$?|$(ran)|$out" "0|nothing|why — waiting."
rm -f "$T/ran"; echo 'exit 0' > "$T/answer"; bash "$T/retry.sh" a.test > /dev/null 2>&1; chk "  or where nobody can be asked yet" "$(ran)" "nothing"
mv "$R/config" "$T/config.away"; bash "$T/retry.sh" a.test > /dev/null 2>&1; chk "  a tree that is no site is not asked about" "$(ran)" "ran"; mv "$T/config.away" "$R/config"
( . "$TOOLS/_site_engine.sh"; site_engine() { shift 2; "$@"; }; ans 'echo why; exit 1'
  eval "$(declare -f site_code_refusal | moved)"
  a="$(site_code_refusal site)|$?"; ans 'exit 1'; b="$(site_code_refusal site)|$?"; ans 'exit 0'; c="$(site_code_refusal site)|$?"; echo 'exit 1' > "$T/answer"; d="$(site_code_refusal site)|$?"
  site_engine() { return 125; }; e="$(site_code_refusal site)|$?"
  printf '%s\n' "$a" "$b" "$c" "$d" "$e" ) > "$T/engine" 2>/dev/null
chk "a host tool hears why not, nothing where root may or the site's copy cannot be asked, and a site that does not answer is a no" \
    "$(paste -sd '#' "$T/engine")" "why|0#site did not say whether root may run its code|0#|1#|1#site did not say whether root may run its code|0"
UP="$ROOT/public_html/utils/upgrade.php"
sed -n '/^\tfunction upgrade_tree_refusal(/,/^\t}/p' "$UP" > "$T/fn.txt"
up() { php -n -r 'eval(file_get_contents($argv[1])); var_export(upgrade_tree_refusal($argv[2], $argv[3]));' "$T/fn.txt" "$R" "$1"; }
ans 'echo why; exit 1'; a="$(up "$T/answer")|$(cat "$T/asked")"; ans 'exit 7'; b="$(up "$T/answer")"; ans 'exit 0'; c="$(up "$T/answer")"; echo 'exit 1' > "$T/answer"; d="$(up "$T/answer")"; e="$(up "$T/none")"
chk "an upgrade hears why not; an answer of no kind is a no; a converger that cannot be asked is not" "$a#$b#$c#$d#$e" "'why'|--check-tree site $R#'the host converger did not answer (exit 7)'#NULL#NULL#NULL"
chk "  and asks before it loads one file of the site" \
    "$(awk '/\$refusal = upgrade_tree_refusal\(/ {a = NR} /^\t*(require|include)(_once)?[ (]/ && !r {r = NR} END {print (a && r && a < r) ? "before" : "after"}' "$UP")" "before"

echo "== a container's start =="
# The start command itself, with its paths moved into the fixture and root's
# programs standing in. Every script of the tree it could reach says that it ran.
K="$T/k"; KR="$K/var/www/html/site"; KT="$KR/maintenance_scripts/install_tools"; KS="$KR/maintenance_scripts/sysadmin_tools"
( umask 022; mkdir -p "$KR/public_html/plugins/one" "$KR/vendor" "$KR/config" "$KR/logs" "$KT" "$KS" "$K/bin" "$K/usr/lib/postgresql/18/bin" "$K/usr/local/lib/joinery" "$K/usr/local/sbin" \
    "$K/var/lib/postgresql/18/main" "$K/var/log/postgresql" "$K/var/run" "$K/etc/cron.d" "$K/etc/logrotate.d" "$K/etc/init.d" "$K/etc/joinery/sites/site" "$K/etc/postgresql/18/main" )
echo 0.8.391 > "$KR/public_html/VERSION"; echo '<?php' > "$KR/config/Globalvars_site.php"; echo 18 > "$K/var/lib/postgresql/18/main/PG_VERSION"
touch "$K/etc/init.d/php8.5-fpm"; echo 'log {{SITENAME}}' > "$KT/logrotate_joinery.conf"
for f in "$KS/tune_postgres_memory.sh" "$KS/tune_php_fpm.sh" "$KT/_pg_admin.sh" "$KT/_site_init.sh" "$KT/_install_declared_dependencies.sh" "$KT/_reconcile_upgradable_assets.sh" \
         "$KT/_site_state.sh" "$KT/_plugin_installers_start.sh" "$KT/_site_supervisor.sh"; do printf 'echo "%s" >> "%s/ran"\n' "$(basename "$f")" "$K" > "$f"; done
printf 'pg_peer_converge() { :; }\npg_admin_auth() { :; }\npg_peer_gate_holds() { :; }\n' >> "$KT/_pg_admin.sh"; chmod 755 "$KT/_site_init.sh"
printf 'case "$1" in --check-tree) exec bash "%s" "$@" ;; esac\necho "converger $*" >> "%s/image"\n' "$RUNNER" "$K" > "$K/usr/local/lib/joinery/_plugin_installers_start.sh"
printf 'echo "supervisor $*" >> "%s/image"\n' "$K" > "$K/usr/local/lib/joinery/_site_supervisor.sh"
for p in chown runuser service pg_isready apache2ctl; do printf '#!/bin/bash\necho "%s $*" >> "%s/did"\n' "$p" "$K" > "$K/bin/$p"; done
printf '#!/bin/bash\n[ "${2:-}" = postgres ] && exec /usr/bin/id "$1"\nexec /usr/bin/id "$@"\n' > "$K/bin/id"
cp "$T/bin/install" "$K/bin/install"; chmod 755 "$K/bin"/*
sed -E "s#(^|[\"' =(<>])/(var|etc|usr)/#\1$K/\2/#g" "$TOOLS/_site_start.sh" > "$K/start.sh"
start() { rm -f "$K/ran" "$K/image" "$K/did" "$K/etc/logrotate.d"/*; ( cd / && env PATH="$K/bin:$PATH" SITENAME=site DOMAIN_NAME=a.test "$@" bash "$K/start.sh" ) > "$K/out" 2>&1; echo $?; }
tree_ran() { [ -s "$K/ran" ] && paste -sd ' ' "$K/ran" || echo nothing; }
image_ran() { [ -s "$K/image" ] && paste -sd ' ' "$K/image" || echo nothing; }
rc="$(start)"
chk "a tree root may run: its own scripts run, to its supervisor" "$rc|$(tree_ran)|$(image_ran)" \
    "0|tune_postgres_memory.sh _pg_admin.sh _install_declared_dependencies.sh _reconcile_upgradable_assets.sh tune_php_fpm.sh _plugin_installers_start.sh _site_supervisor.sh|nothing"
chk "  and its code is made root's" "$(grep -c "^chown -R root:root $KR/public_html $KR/maintenance_scripts\$" "$K/did")|$(cat "$K/etc/logrotate.d/joinery-site")" "1|log site"
for how in "one folder below the top" "the whole of it" "no answer"; do
    case "$how" in one*) chmod o+w "$KR/public_html/plugins/one"; rc="$(start)"; chmod o-w "$KR/public_html/plugins/one" ;;
        the*) rc="$(start JOINERY_WEB_USER="$ME")" ;;
        no*) mv "$K/usr/local/lib/joinery/_plugin_installers_start.sh" "$K/away"; rc="$(start)"; mv "$K/away" "$K/usr/local/lib/joinery/_plugin_installers_start.sh" ;; esac
    chk "the web user's, $how: not one of its scripts runs, and the site starts on the image's own" \
        "$rc|$(tree_ran)|$(image_ran)" "0|nothing|$([ "$how" = "no answer" ] || echo "converger site ")supervisor site"
    chk "  nothing of its code changes hands, its log rules are not root's to read, and its database step is the web user's" \
        "$(grep -c "^chown.*/\(public_html\|maintenance_scripts\|vendor\|config\)" "$K/did")|$(ls "$K/etc/logrotate.d" | wc -l)|$(grep -c '^runuser -u www-data .*update_database.php' "$K/did")" "0|0|1"
done
chk "  and the log says so" "$(grep -c "^WARNING: " "$K/out")|$(grep -c 'nothing of its code runs as root until a person has settled it' "$K/out")" "2|1"
chmod o+w "$KR/public_html/plugins/one"; RC="$K/usr/local/sbin/joinery-host-converger"
echo older > "$RC"; start > /dev/null
chk "root's command left by an older release, which would run the tree every minute, becomes the image's" \
    "$(cmp -s "$RC" "$K/usr/local/lib/joinery/_plugin_installers_start.sh" && echo same)|$(stat -c %a "$RC")" "same|755"
echo '# newer --check-tree)' > "$RC"; start > /dev/null; chk "  one that can be asked is left alone" "$(cat "$RC")" "# newer --check-tree)"
touch "$K/etc/joinery/sites/site/state"; rc="$(start)"; rm -f "$K/etc/joinery/sites/site/state"
chk "a quiet site whose quiet nothing of root's could hold does not start" "$rc|$(tree_ran)|$(image_ran)|$(grep -c '^service' "$K/did")|$(grep -c '^FATAL: site is quiet' "$K/out")" "1|nothing|nothing|0|1"
mv "$KR/config/Globalvars_site.php" "$K/"; rc="$(start)"; mv "$K/Globalvars_site.php" "$KR/config/"
chk "nor does one that was never set up" "$rc|$(tree_ran)|$(grep -c '^FATAL: site is not set up yet' "$K/out")" "1|nothing|1"
chmod o-w "$KR/public_html/plugins/one"
DF="$TOOLS/Dockerfile.template"
chk "the start asks the image's copy, never root's command, which a site's older release may have put there" \
    "$(grep -v '^#' "$TOOLS/_site_start.sh" | grep -c 'joinery-host-converger --check-tree')|$(grep -v '^#' "$TOOLS/_site_start.sh" | grep -c 'bash /usr/local/lib/joinery/_plugin_installers_start.sh --check-tree')" "0|1"
chk "the image carries root's own copy of each, and its health check names nothing of the site's" \
    "$(grep -A1 '^COPY maintenance_scripts/install_tools/_plugin_installers_start.sh /usr/local/lib/joinery/_plugin_installers_start.sh$' "$DF" | grep -c '^RUN install -m 755 /usr/local/lib/joinery/_plugin_installers_start.sh /usr/local/sbin/joinery-host-converger$')|$(grep -c '^COPY maintenance_scripts/install_tools/_site_supervisor.sh /usr/local/lib/joinery/_site_supervisor.sh$' "$DF")|$(sed -n '/^HEALTHCHECK/,/[^\\]$/p' "$DF" | tail -1 | sed 's/^ *//')" \
    "1|1|CMD bash /usr/local/lib/joinery/_site_supervisor.sh --check"

echo ""
echo "web_user_tree gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
