#!/bin/bash
# @joinery-test
# name: remove_account
# tier: db
# slow: true
# env: dev-only
# needs: []
# timeout: 120
# covers: [maintenance_scripts/sysadmin_tools/remove_account.sh, maintenance_scripts/sysadmin_tools/host_runner_lock.sh, maintenance_scripts/sysadmin_tools/recreate_site.sh, maintenance_scripts/install_tools/install.sh, maintenance_scripts/install_tools/_site_run_spec.sh, maintenance_scripts/install_tools/_site_engine.sh, maintenance_scripts/sysadmin_tools/remove_site_certificate.sh, maintenance_scripts/install_tools/_pg_admin.sh, maintenance_scripts/install_tools/_config_value.php]
#
# remove_account.sh is the tested host teardown that the Server Manager
# decommission_node job ships and runs to permanently delete a site. What makes
# it safe to drive from a job:
#
#   * "nothing to remove" is idempotent success — a re-run (or a teardown that
#     already happened) prints REMOVE_ACCOUNT_NOTHING and exits 0, never exit 1.
#   * a real removal prints REMOVE_ACCOUNT_OK and leaves no container, none of
#     the site's volumes, and no image behind.
#   * it touches nothing of another site on the same machine, however that
#     site is named (getjoinery_developers beside getjoinery, a <site>_test or
#     <site>-le-ssl site, a container whose ID starts with the site's name).
#
# The static section checks the marker contract and that the script's list of
# a site's volumes is install.sh's. The end-to-end section runs the whole
# script without root under a scratch root (REMOVE_ACCOUNT_ROOT) with stub
# docker, Apache, systemctl and dropdb, and asserts what each run removed and
# kept. The behavioral section builds a throwaway container + volume and
# removes it for real — that half needs root and a usable Docker, so on a box
# without them it is skipped with a logged reason rather than silently passing.

set -uo pipefail
# This box's own apt must not hold a tick here.
export JOINERY_PACKAGE_RUN=no

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/remove_account.sh"

passed=0; failed=0
chk() { # chk "label" actual expected
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

echo "== Static contract =="

if [ ! -f "$SCRIPT" ]; then
    echo "  FAIL: remove_account.sh not found at $SCRIPT"
    echo "RESULT: 0 passed, 1 failed"
    exit 1
fi

bash -n "$SCRIPT" 2>/dev/null && synok=yes || synok=no
chk "remove_account.sh is valid bash" "$synok" "yes"

grep -q "REMOVE_ACCOUNT_NOTHING" "$SCRIPT" && nothing=yes || nothing=no
chk "emits a REMOVE_ACCOUNT_NOTHING marker" "$nothing" "yes"
grep -q "REMOVE_ACCOUNT_OK" "$SCRIPT" && okmark=yes || okmark=no
chk "emits a REMOVE_ACCOUNT_OK marker on success" "$okmark" "yes"
grep -q 'grep[^|]*"\^\${SITE_NAME}' "$SCRIPT" && pfx=yes || pfx=no
chk "never picks anything by a site-name prefix" "$pfx" "no"

echo "== One list of a site's volumes =="

# install.sh's ALL_SITE_VOLUMES, _site_run_spec.sh's RUN_SPEC_VOLUMES and this
# script's SITE_VOLUME_SUFFIXES name the same volumes.
INSTALL_SH="$ROOT/maintenance_scripts/install_tools/install.sh"
RUN_SPEC_SH="$ROOT/maintenance_scripts/install_tools/_site_run_spec.sh"
norm() { tr ' ' '\n' | grep -v '^$' | sort | tr '\n' ' '; }
mine="$(sed -n 's/^SITE_VOLUME_SUFFIXES="\(.*\)"$/\1/p' "$SCRIPT" | norm)"
installs="$(sed -n '/^ALL_SITE_VOLUMES=(/,/^)/p' "$INSTALL_SH" | sed '1d;$d' | norm)"
runspec="$(sed -n '/^RUN_SPEC_VOLUMES=(/,/^)/p' "$RUN_SPEC_SH" | sed '1d;$d' | sed 's/"\([a-z_]*\):.*/\1/' | norm)"
[ -n "$mine" ] && n=yes || n=no
chk "SITE_VOLUME_SUFFIXES is set" "$n" "yes"
chk "matches install.sh ALL_SITE_VOLUMES" "$mine" "$installs"
chk "matches _site_run_spec.sh RUN_SPEC_VOLUMES" "$mine" "$runspec"

echo "== End to end under a scratch root =="

T="$(mktemp -d)"
BIN="$T/bin"; RUN="$T/run"; D="$T/docker"
mkdir -p "$BIN" "$RUN"
# The script under test runs from beside a stub remove_site_certificate.sh.
cp "$SCRIPT" "$RUN/remove_account.sh"
cp "$(dirname "$SCRIPT")/host_runner_lock.sh" "$RUN/host_runner_lock.sh"
cat > "$RUN/remove_site_certificate.sh" <<'STUB'
#!/bin/bash
echo "{\"name\":\"$1\",\"letsencrypt\":\"removed\"}"
STUB

# Stub docker: state in $D/{containers,volumes,networks,images}, one name per
# line; every call is logged. stop/rm of a name that is not a container fails,
# as real docker does after its ID-prefix fallback finds nothing.
drop_line() { grep -vxF "$2" "$1" > "$1.new"; mv "$1.new" "$1"; }
cat > "$BIN/docker" <<STUB
#!/bin/bash
D="$D"
echo "\$*" >> "\$D/log"
has() { grep -qxF "\$2" "\$D/\$1"; }
drop() { grep -vxF "\$2" "\$D/\$1" > "\$D/\$1.new"; mv "\$D/\$1.new" "\$D/\$1"; }
case "\$1 \${2:-}" in
    "info "*)       [ -f "\$D/down" ] && exit 1; exit 0 ;;
    "ps -a")        cat "\$D/containers" ;;
    "volume ls")    cat "\$D/volumes" ;;
    "volume rm")    has volumes "\$3" || exit 1; grep -qxF "\$3" "\$D/in_use" && exit 1; drop volumes "\$3" ;;
    "network inspect") has networks "\$3" ;;
    "network rm")   has networks "\$3" && drop networks "\$3" ;;
    "images "*)     cat "\$D/images" ;;
    "rmi "*)        has images "\$2" && drop images "\$2" ;;
    "inspect -f")   case "\$3" in
                        *Config.Image*) cat "\$D/image_\$4" 2>/dev/null ;;
                        *Mounts*)       cat "\$D/mounts_\$4" 2>/dev/null ;;
                    esac ;;
    "stop "*)       has containers "\$2" ;;
    "rm "*)         has containers "\$2" && drop containers "\$2" ;;
    *)              exit 0 ;;
esac
STUB
for c in a2dissite apache2ctl; do printf '#!/bin/bash\necho "%s $*" >> "%s/log"\n' "$c" "$D" > "$BIN/$c"; done
cat > "$BIN/systemctl" <<STUB
#!/bin/bash
echo "systemctl \$*" >> "$D/log"
[ "\$1" = "is-enabled" ] && { [ -f "$D/enabled" ]; exit \$?; }
[ "\$1 \$2" = "disable --now" ] && [ -f "$D/stopfail" ] && exit 1
exit 0
STUB
# Stub PostgreSQL: the databases in $D/databases. dropdb logs its arguments and
# the password it was handed, and fails when $D/dropfail or $D/pgdown exists; psql lists the
# databases, warns first when $D/pgwarn exists, or fails as an unreachable server does when $D/pgdown exists.
cat > "$BIN/dropdb" <<STUB
#!/bin/bash
echo "dropdb \$* pw=\${PGPASSWORD:-}" >> "$D/log"
[ -f "$D/pgdown" ] && { echo 'dropdb: error: connection to server on socket failed: fe_sendauth: no password supplied' >&2; exit 1; }
[ -f "$D/dropfail" ] && { echo 'dropdb: error: database removal failed: ERROR:  permission denied' >&2; exit 1; }
db="\${@: -1}"
grep -vxF "\$db" "$D/databases" > "$D/databases.new"; mv "$D/databases.new" "$D/databases"
STUB
cat > "$BIN/psql" <<STUB
#!/bin/bash
echo "psql pw=\${PGPASSWORD:-}" >> "$D/log"
[ -f "$D/pgwarn" ] && echo 'WARNING:  database "postgres" has a collation version mismatch' >&2
[ -f "$D/pgdown" ] && { echo 'psql: error: connection to server on socket failed: fe_sendauth: no password supplied' >&2; exit 2; }
# "Is there a database of this name?" (site_database_here) answers 1 or nothing.
case "\$*" in
    *"pg_database WHERE datname = '"*) a="\$*"; n="\${a##*datname = \\'}"; n="\${n%%\\'*}"; grep -qxF -- "\$n" "$D/databases" && echo 1; exit 0 ;;
esac
cat "$D/databases"
STUB
chmod +x "$BIN"/* "$RUN"/*.sh

# A machine with no docker command at all: the stubs but docker, and links to
# only the tools the script uses, so a real Docker on this box is never reached.
NOD="$T/nodocker"; SYS="$T/sys"
mkdir -p "$NOD" "$SYS"
for c in a2dissite apache2ctl systemctl dropdb psql; do cp "$BIN/$c" "$NOD/$c"; done
for c in bash grep sed sort tr cut dirname rm mkdir cat ls mv tail head wc timeout touch cp env id flock date chmod tee mktemp; do
    ln -s "$(command -v "$c")" "$SYS/$c"
done
run_nodocker() { PATH="$NOD:$SYS" REMOVE_ACCOUNT_ROOT="$T/fs" bash "$RUN/remove_account.sh" "$@" -y 2>&1; }

# A fresh machine: an empty Docker and an empty file tree.
reset() {
    rm -rf "${D:?}" "${T:?}/fs"
    mkdir -p "$D" "$T/fs/var/www/html" "$T/fs/etc/apache2/sites-available" "$T/fs/etc/joinery/sites" "$T/fs/root"
    for f in containers volumes networks images in_use log databases; do : > "$D/$f"; done
}
# A container site: container, its volumes, network, image, state dir,
# host-side logs folder and proxy vhost naming its certificate.
container_site() {
    local s="$1" v
    echo "$s" >> "$D/containers"
    echo "joinery-${s}" > "$D/image_${s}"
    : > "$D/mounts_${s}"
    for v in $mine; do echo "${s}_${v}" >> "$D/volumes"; printf 'volume:%s:/var/lib/docker/volumes/%s/_data ' "${s}_${v}" "${s}_${v}" >> "$D/mounts_${s}"; done
    echo "${s}_net" >> "$D/networks"
    echo "joinery-${s}:latest" >> "$D/images"
    mkdir -p "$T/fs/etc/joinery/sites/$s" "$T/fs/var/www/html/$s/logs"
    echo "network=${s}_net" > "$T/fs/etc/joinery/sites/$s/run_spec"
    printf 'ServerName %s.example\nServerAlias www.%s.example\nSSLCertificateFile /etc/letsencrypt/live/%s.example/fullchain.pem\nErrorLog /var/www/html/%s/logs/proxy_error.log\n' "$s" "$s" "$s" "$s" \
        > "$T/fs/etc/apache2/sites-available/$s.conf"
}
# render_vhost.sh's two records beside a site's vhost, and how many of them are there.
records() { local s; for s in "$@"; do touch "$T/fs/etc/apache2/sites-available/.$s.conf.rendered" "$T/fs/etc/apache2/sites-available/.$s.conf.refused"; done; }
kept_records() { ls -A "$T/fs/etc/apache2/sites-available" | grep -cE "^\\.$1\\.conf\\.(rendered|refused)\$"; }
in_use() { local v; for v in $mine; do echo "${1}_${v}" >> "$D/in_use"; done; }
run() { PATH="$BIN:$PATH" REMOVE_ACCOUNT_ROOT="$T/fs" bash "$RUN/remove_account.sh" "$@" -y 2>&1; }
logged() { grep -c -- "$1" "$D/log" | tr -d ' '; }
there() { [ -e "$T/fs$1" ] && echo yes || echo no; }

# --- A: getjoinery beside getjoinery_developers, getjoinery_orgs and a site
# --- named getjoinery_test, all running; getjoinery left a rebase behind.
reset
container_site getjoinery
for s in getjoinery_developers getjoinery_orgs getjoinery_test; do container_site "$s"; in_use "$s"; done
echo "getjoinery_postgres_pg16" >> "$D/volumes"
printf 'joinery-getjoinery:%s\n' pre-rebase-pg16 previous failed next >> "$D/images"
echo "joinery-getjoinery_orgs:previous" >> "$D/images"
mkdir -p "$T/fs/root/rebase/getjoinery" "$T/fs/root/rebase/getjoinery_orgs"
mkdir -p "$T/fs/var/lib/joinery/site-refresh/held" "$T/fs/var/log/joinery/recreate"
for s in getjoinery getjoinery_orgs; do
    touch "$T/fs/etc/joinery/sites/$s/replacing" "$T/fs/etc/joinery/sites/$s/recreate.env" \
        "$T/fs/var/lib/joinery/site-refresh/held/$s" "$T/fs/var/log/joinery/recreate/$s."{failed,build}.log
done
mkdir -p "$T/fs/var/lib/joinery/sites/getjoinery/domain_sets/20260101_000000" "$T/fs/var/lib/joinery/sites/getjoinery_orgs/domain_sets"
touch "$T/fs/etc/joinery/sites/getjoinery/held" "$T/fs/etc/joinery/sites/getjoinery/suspended" "$T/fs/etc/joinery/sites/getjoinery/quiet" \
    "$T/fs/etc/joinery/sites/getjoinery/forward" "$T/fs/etc/joinery/sites/getjoinery/certificate-staged"
# A certificate retry armed for its name, and one for a sibling's.
mkdir -p "$T/fs/etc/joinery/ssl-retry"
touch "$T/fs/etc/joinery/ssl-retry/getjoinery.example.conf" "$T/fs/etc/joinery/ssl-retry/getjoinery_orgs.example.conf"
# Its disk allowance on a disk pool (docker_disk_pool.sh), beside two
# neighbours' whose names begin with getjoinery's, one of them a site named
# getjoinery_deploy, whose project's name is what getjoinery's deploy
# project's was before it took a dot.
touch "$T/fs/etc/joinery/sites/getjoinery/disk_allowance"
printf 'joinery_getjoinery:1000000001\njoinery_getjoinery.backups:1000000002\njoinery_getjoinery.deploy:1000000003\njoinery_getjoinery_developers:1000000004\njoinery_getjoinery_deploy:1000000005\n' > "$T/fs/etc/projid"
printf '1000000001:/v/getjoinery_uploads\n1000000001:/v/getjoinery_code\n1000000002:/v/getjoinery_backups\n1000000003:/v/getjoinery_deploy\n1000000004:/v/getjoinery_developers_uploads\n1000000005:/v/getjoinery_deploy_uploads\n' > "$T/fs/etc/projects"
cp "$T/fs/etc/apache2/sites-available/getjoinery.conf" "$T/fs/etc/apache2/sites-available/getjoinery.conf.before-render.1"
records getjoinery getjoinery_developers getjoinery_orgs getjoinery_test
out="$(run getjoinery)"; rc=$?
chk "A: getjoinery removal verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED getjoinery$')" "1"
chk "A: exit 0" "$rc" "0"
chk "A: none of getjoinery's volumes left" "$(grep -cE '^getjoinery_[a-z_]+$' "$D/volumes" | tr -d ' ')" "51"
chk "A: getjoinery's own seventeen gone" "$(for v in $mine; do grep -xF "getjoinery_$v" "$D/volumes"; done | wc -l | tr -d ' ')" "0"
chk "A: its disk allowance's projects and mark go; the neighbours' stay, a_deploy's too" \
    "$(cut -d: -f1 "$T/fs/etc/projid" | paste -sd,)|$(cut -d: -f1 "$T/fs/etc/projects" | sort -u | paste -sd,)|$(there /etc/joinery/sites/getjoinery/disk_allowance)" \
    "joinery_getjoinery_developers,joinery_getjoinery_deploy|1000000004,1000000005|no"
chk "A: the rebase's kept database gone" "$(grep -cxF getjoinery_postgres_pg16 "$D/volumes")" "0"
chk "A: no docker call names a sibling" "$(grep -cE 'getjoinery_(developers|orgs|test)' "$D/log")" "0"
chk "A: siblings' containers all there" "$(grep -cE '^getjoinery_(developers|orgs|test)$' "$D/containers")" "3"
chk "A: siblings' images all there" "$(grep -cE '^joinery-getjoinery_(developers|orgs|test):latest$' "$D/images")" "3"
chk "A: getjoinery's images gone, the ones kept to go back to with them" "$(grep -c '^joinery-getjoinery:' "$D/images")" "0"
chk "A: what a stopped replacement left is gone, and a sibling's is kept" \
    "$(find "$T/fs/etc/joinery/sites" "$T/fs/var/lib/joinery/site-refresh" "$T/fs/var/log/joinery" \( -name replacing -o -name recreate.env -o -path '*/held/*' -o -name '*.log' \) -type f | sed "s|$T/fs||" | sort | tr '\n' ' ')" \
    "/etc/joinery/sites/getjoinery_orgs/recreate.env /etc/joinery/sites/getjoinery_orgs/replacing /var/lib/joinery/site-refresh/held/getjoinery_orgs /var/log/joinery/recreate/getjoinery_orgs.build.log /var/log/joinery/recreate/getjoinery_orgs.failed.log "
chk "A: the image a sibling goes back to is kept" "$(grep -cxF joinery-getjoinery_orgs:previous "$D/images")" "1"
chk "A: sibling getjoinery_test's host folder kept" "$(there /var/www/html/getjoinery_test/logs)" "yes"
chk "A: sibling vhosts kept" "$(ls "$T/fs/etc/apache2/sites-available" | grep -c '^getjoinery_')" "3"
chk "A: getjoinery's vhost and its backup gone" "$(ls "$T/fs/etc/apache2/sites-available" | grep -c '^getjoinery\.conf')" "0"
chk "A: the records of its vhost go, every sibling's stay" \
    "$(kept_records getjoinery):$(kept_records 'getjoinery_(developers|orgs|test)')" "0:6"
chk "A: no database dropped on a Docker host" "$(logged '^dropdb')" "0"
chk "A: root's own folder for it goes, with the vhosts kept for a rollback of its domain; a sibling's stays" \
    "$(there /var/lib/joinery/sites/getjoinery)|$(there /var/lib/joinery/sites/getjoinery_orgs/domain_sets)" "no|yes"
chk "A: rebase work dir gone" "$(there /root/rebase/getjoinery)" "no"
chk "A: a sibling's rebase work dir kept" "$(there /root/rebase/getjoinery_orgs)" "yes"
chk "A: held, quiet, forward, certificate-staged and suspended marks gone" "$(ls "$T/fs/etc/joinery/sites/getjoinery" | wc -l | tr -d ' ')" "0"
chk "A: and its state folder with them, once empty (B24)" "$(there /etc/joinery/sites/getjoinery)" "no"
chk "A: its certificate retry stopped, the sibling's kept (B15)" \
    "$(there /etc/joinery/ssl-retry/getjoinery.example.conf):$(logged 'disable --now joinery-ssl-retry@getjoinery.example.timer'):$(there /etc/joinery/ssl-retry/getjoinery_orgs.example.conf):$(logged 'joinery-ssl-retry@getjoinery_orgs')" \
    "no:1:yes:0"
chk "A: sibling state kept" "$(there /etc/joinery/sites/getjoinery_orgs/run_spec)" "yes"
chk "A: its certificate handed to remove_site_certificate.sh" "$(echo "$out" | grep -c 'getjoinery.example.*removed')" "1"

# --- B: a hex name whose container is gone; only a volume is left. docker stop
# --- and rm would fall back to an ID prefix, so they must not be called.
reset
echo "cafe_code" >> "$D/volumes"
container_site cafe12
out="$(run cafe)"; rc=$?
chk "B: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED cafe$')" "1"
chk "B: docker stop never called" "$(logged '^stop ')" "0"
chk "B: docker rm never called" "$(logged '^rm ')" "0"
chk "B: container cafe12 untouched" "$(grep -cxF cafe12 "$D/containers")" "1"

# --- C: Docker installed and enabled but not answering: refuse, touch nothing.
reset
container_site getjoinery
touch "$D/down" "$D/enabled"
out="$(run getjoinery)"; rc=$?
chk "C: refuses (exit 1)" "$rc" "1"
chk "C: no OK or VERIFIED marker" "$(echo "$out" | grep -cE 'REMOVE_ACCOUNT_OK|DECOMMISSION_VERIFIED')" "0"
chk "C: proxy vhost kept" "$(there /etc/apache2/sites-available/getjoinery.conf)" "yes"
chk "C: Apache never touched" "$(logged '^a2dissite')" "0"

# --- C2: Docker answers at the start and stops mid-run: the verdict fails.
reset
container_site getjoinery
cat > "$BIN/a2dissite" <<STUB
#!/bin/bash
touch "$D/down"
STUB
chmod +x "$BIN/a2dissite"
out="$(run getjoinery)"; rc=$?
chk "C2: cannot verify when Docker stops answering" "$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY getjoinery$')" "1"
printf '#!/bin/bash\necho "a2dissite $*" >> "%s/log"\n' "$D" > "$BIN/a2dissite"

# --- D: a bare-metal site with its test twin, no Docker at all.
reset
mkdir -p "$T/fs/var/www/html/foo/public_html" "$T/fs/var/www/html/foo_test/public_html"
echo "DocumentRoot /var/www/html/foo/public_html" > "$T/fs/etc/apache2/sites-available/foo.conf"
printf 'foo\nfoo_test\npostgres\n' > "$D/databases"
mkdir -p "$T/fs/etc/joinery/new-site"; touch "$T/fs/etc/joinery/new-site/foo" "$T/fs/etc/joinery/new-site/food"
out="$(run_nodocker foo)"; rc=$?
chk "D: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED foo$')" "1"
chk "D: web root gone" "$(there /var/www/html/foo)" "no"
chk "D: test twin gone" "$(there /var/www/html/foo_test)" "no"
chk "D: the mark of an install that never finished goes with it, another name's stays" "$(there /etc/joinery/new-site/foo)|$(there /etc/joinery/new-site/food)" "no|yes"
touch "$T/fs/etc/joinery/new-site/foo"
out="$(run_nodocker foo)"
chk "D: and a run that finds nothing of the site clears it too" "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING foo$')|$(there /etc/joinery/new-site/foo)" "1|no"
chk "D: both databases dropped, never prompting, their connections ended" "$(grep -cE '^dropdb -w --force --if-exists -U postgres foo(_test)? ' "$D/log")" "2"

# --- D2: run from the site's own tree, as on a site's own machine: the script's
# --- folder goes with the site, and the certificate still goes after the vhost.
reset
OWN="$T/fs/var/www/html/own/maintenance_scripts/sysadmin_tools"
mkdir -p "$OWN" "$T/fs/var/www/html/own/public_html"
cp "$RUN"/*.sh "$OWN/"
printf 'ServerName own.example\nDocumentRoot /var/www/html/own/public_html\nSSLCertificateFile /etc/letsencrypt/live/own.example/fullchain.pem\n' \
    > "$T/fs/etc/apache2/sites-available/own.conf"
out="$(PATH="$NOD:$SYS" REMOVE_ACCOUNT_ROOT="$T/fs" bash "$OWN/remove_account.sh" own -y 2>&1)"; rc=$?
chk "D2: verifies, its own folder gone" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED own$')|$rc|$(there /var/www/html/own)" "1|0|no"
chk "D2: its certificate handed to remove_site_certificate.sh, none kept" \
    "$(echo "$out" | grep -c '"own.example","letsencrypt":"removed"')|$(echo "$out" | grep -c 'WARNING: certificate')" "1|0"

# --- E: a bare-metal site whose <site>_test and <site>-le-ssl are sites of their own.
reset
mkdir -p "$T/fs/var/www/html/bar/public_html" "$T/fs/var/www/html/bar_test/public_html" "$T/fs/var/www/html/bar-le-ssl/public_html"
echo "DocumentRoot /var/www/html/bar/public_html" > "$T/fs/etc/apache2/sites-available/bar.conf"
echo "DocumentRoot /var/www/html/bar_test/public_html" > "$T/fs/etc/apache2/sites-available/bar_test.conf"
echo "DocumentRoot /var/www/html/bar-le-ssl/public_html" > "$T/fs/etc/apache2/sites-available/bar-le-ssl.conf"
out="$(run bar)"; rc=$?
chk "E: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED bar$')" "1"
chk "E: site bar_test's files kept" "$(there /var/www/html/bar_test/public_html)" "yes"
chk "E: site bar_test's database kept" "$(logged '^dropdb .* bar_test ')" "0"
chk "E: site bar-le-ssl's vhost kept" "$(there /etc/apache2/sites-available/bar-le-ssl.conf)" "yes"
chk "E: bar-le-ssl never disabled" "$(logged 'a2dissite bar-le-ssl')" "0"

# --- G (B2): a bare-metal site's databases are dropped with its own config's
# --- password, read before the folder holding it goes; the test suite's
# --- database (its dbname_test) too; never another's.
bare_site() {  # NAME [DOMAIN]
    mkdir -p "$T/fs/var/www/html/$1/public_html" "$T/fs/var/www/html/$1/config"
    printf "<?php\n\$this->settings['dbname'] = '%s';\n\$this->settings['dbpassword'] = 's3cret-%s';\n\$this->settings['dbname_test'] = 'test_%s';\n" "$1" "$1" "$1" \
        > "$T/fs/var/www/html/$1/config/Globalvars_site.php"
    printf 'ServerName %s\nDocumentRoot /var/www/html/%s/public_html\n' "${2:-$1.example}" "$1" > "$T/fs/etc/apache2/sites-available/$1.conf"
}
reset
bare_site gee
printf 'gee\ntest_gee\ngee_other\ntest_gee_other\npostgres\n' > "$D/databases"
out="$(run_nodocker gee)"; rc=$?
chk "G: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED gee$')|$rc" "1|0"
# Root signs in to PostgreSQL by peer: no password, and never the site's.
chk "G: dropdb signs in by peer and never prompts" \
    "$(grep -c '^dropdb -w --force --if-exists -U postgres gee pw=$' "$D/log")" "1"
chk "G: the test suite's database goes with it" "$(grep -cxF test_gee "$D/databases")" "0"
chk "G: databases named like it stay" "$(grep -cE '^(test_)?gee_other$' "$D/databases")" "2"
# The database list before the drops and at the verdict, and each of the two
# roles (joinery_gee, joinery_test_gee) asked before its drop and at the verdict.
chk "G: PostgreSQL is asked by peer every time, never with the site's password" "$(grep -c '^psql pw=s3cret-gee$' "$D/log")|$(grep -c '^psql pw=$' "$D/log")" "0|6"

# --- G2: a drop that fails is said, and the site is not verified gone.
reset
bare_site gee
printf 'gee\npostgres\n' > "$D/databases"
touch "$D/dropfail"
out="$(run_nodocker gee)"; rc=$?
chk "G2: the failure is said" "$(echo "$out" | grep -c "database 'gee' was not removed: dropdb: error")" "1"
chk "G2: and the verdict names it" \
    "$(echo "$out" | grep -c 'Database still present: gee')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY gee$')|$rc" "1|1|1"

# --- G3: PostgreSQL cannot be asked: the removal goes on, the verdict says why.
reset
bare_site gee
touch "$D/pgdown"
out="$(run_nodocker gee)"; rc=$?
chk "G3: the files go regardless" "$(there /var/www/html/gee)" "no"
chk "G3: the verdict says the databases could not be checked, in PostgreSQL's words" \
    "$(echo "$out" | grep -c 'could not be asked whether the databases are gone: psql: error')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY gee$')" "1|1"

# --- H (B96): a companion test site with its own vhost (_site_init.sh 3.16),
# --- serving test.<the site's domain>, is the site's and goes with it.
reset
bare_site hay hay.example
bare_site hay_test test.hay.example
records hay hay_test
printf 'hay\nhay_test\ntest_hay\ntest_hay_test\npostgres\n' > "$D/databases"
out="$(run_nodocker hay)"; rc=$?
chk "H: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED hay$')|$rc" "1|0"
chk "H: the test site's files and vhost go" "$(there /var/www/html/hay_test):$(there /etc/apache2/sites-available/hay_test.conf)" "no:no"
chk "H: the records of both vhosts go" "$(kept_records 'hay(_test)?')" "0"
chk "H: its vhost is disabled first" "$(logged '^a2dissite hay_test.conf')" "1"
chk "H: all four databases go" "$(grep -c 'hay' "$D/databases")" "0"

# --- H2: a <site>_test whose vhost serves another name is a site of its own.
reset
bare_site hay hay.example
bare_site hay_test other.example
records hay hay_test
printf 'hay\nhay_test\npostgres\n' > "$D/databases"
out="$(run_nodocker hay)"; rc=$?
chk "H2: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED hay$')" "1"
chk "H2: hay_test's files, vhost and database are kept" \
    "$(there /var/www/html/hay_test/config/Globalvars_site.php):$(there /etc/apache2/sites-available/hay_test.conf):$(grep -cxF hay_test "$D/databases")" "yes:yes:1"

chk "H2: hay's records go, hay_test's are kept" "$(kept_records hay):$(kept_records hay_test)" "0:2"

# --- I (B3): the removal holds the host converger's lock throughout, and a
# --- lock already held past the wait refuses before anything goes.
reset
bare_site eye
mkdir -p "$T/fs/var/www/html/eye/cache"
printf '#!/bin/bash\nexec 8>>"%s"\nflock -n 8 && echo free >> "%s/lockseen" || echo held >> "%s/lockseen"\n' \
    "$T/fs/var/www/html/eye/cache/host_installers.lock" "$D" "$D" > "$NOD/a2dissite"
chmod +x "$NOD/a2dissite"
out="$(run_nodocker eye)"; rc=$?
chk "I: the converger's lock is held while the site goes" "$(cat "$D/lockseen" 2>/dev/null)" "held"
cp "$BIN/a2dissite" "$NOD/a2dissite"
reset
bare_site eye
mkdir -p "$T/fs/var/www/html/eye/cache"
( exec 9>>"$T/fs/var/www/html/eye/cache/host_installers.lock"; flock 9; touch "$D/holding"; sleep 4 ) &
HOLDER=$!
for _ in $(seq 1 40); do [ -e "$D/holding" ] && break; sleep 0.05; done
out="$(JOINERY_LOCK_WAIT_SECONDS=1 run_nodocker eye)"; rc=$?
wait "$HOLDER"
chk "I: a converger run that will not finish refuses the removal" \
    "$rc|$(echo "$out" | grep -c 'host runner lock is held.*Nothing was removed')" "1|1"
chk "I: and nothing was removed" "$(there /var/www/html/eye/config/Globalvars_site.php):$(logged '^a2dissite')" "yes:0"

# --- I2: a container site is not removed while recreate_site.sh replaces its
# --- container, and none is replaced while it is being removed: one lock.
reset
container_site ivy
LOCK="$T/fs/run/joinery/recreate.ivy.lock"
mkdir -p "$(dirname "$LOCK")"
( exec 8>>"$LOCK"; flock 8; touch "$D/holding"; while [ ! -e "$D/let_go" ]; do sleep 0.05; done ) &
HOLDER=$!
for _ in $(seq 1 100); do [ -e "$D/holding" ] && break; sleep 0.05; done
before="$(cat "$D"/{containers,volumes,networks,images} | cksum)"
out="$(run ivy)"; rc=$?
chk "I2: a site whose container is being replaced is not removed, and that is said" \
    "$rc|$(echo "$out" | grep -c "container of 'ivy' is being made, replaced or removed by another run.*Nothing was removed")|$(echo "$out" | grep -cE '^(DECOMMISSION_VERIFIED|REMOVE_ACCOUNT)')" "1|1|0"
chk "I2: and nothing of it changed" \
    "$([ "$(cat "$D"/{containers,volumes,networks,images} | cksum)" = "$before" ] && echo same)|$(there /etc/joinery/sites/ivy/run_spec)|$(there /etc/apache2/sites-available/ivy.conf)|$(logged '^\(stop\|rm\|rmi\) ')" "same|yes|yes|0"
out="$( { run ivy; echo "rc=$?"; } 5>>"$LOCK" )"
chk "I2: a caller that has the lock's file open and does not hold it is refused too" \
    "$(echo "$out" | grep -c 'by another run')|$(echo "$out" | tail -n 1)" "1|rc=1"
touch "$D/let_go"; wait "$HOLDER"
# As install.sh does it: it holds the lock on 5 and runs this script.
out="$( { flock -n 5 && run ivy; echo "rc=$?"; } 5>>"$LOCK" )"
chk "I2: a caller that holds the lock itself is not refused (install.sh, after a copy that failed)" \
    "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED ivy$')|$(echo "$out" | tail -n 1)" "1|rc=0"
reset
container_site ivy
cp "$BIN/a2dissite" "$T/a2dissite.kept"
printf '#!/bin/bash\nflock -n "%s" true && echo free >> "%s/lockseen" || echo held >> "%s/lockseen"\n' "$LOCK" "$D" "$D" > "$BIN/a2dissite"
out="$(run ivy)"; rc=$?
chk "I2: the lock is held while the site goes, and free afterwards" \
    "$rc|$(sort -u "$D/lockseen" 2>/dev/null)|$(flock -n "$LOCK" true && echo free)" "0|held|free"
mv "$T/a2dissite.kept" "$BIN/a2dissite"
grep -q 'recreate\.\${SITENAME}\.lock' "$INSTALL_SH" && grep -q 'exec 5>>"\$RLOCK"' "$INSTALL_SH" \
    && grep -q 'recreate\.\${SITE}\.lock' "$(dirname "$SCRIPT")/recreate_site.sh" && same=yes || same=no
chk "I2: install.sh and recreate_site.sh take the lock of the same name" "$same" "yes"

# --- J (B97): the machine's host converger, when its unit runs for this site,
# --- goes with it; the agent's support bundle installs the machine's own.
converger_unit() {  # SITE
    mkdir -p "$T/fs/etc/systemd/system"
    printf '[Service]\nType=oneshot\nExecStart=/bin/bash /usr/local/sbin/joinery-host-converger --when-changed %s /var/www/html/%s\n' "$1" "$1" \
        > "$T/fs/etc/systemd/system/joinery-host-converger.service"
    printf '[Timer]\nOnCalendar=*:*\n' > "$T/fs/etc/systemd/system/joinery-host-converger.timer"
    printf '[Path]\nPathChanged=/var/www/html/%s/cache/root_requests\n' "$1" > "$T/fs/etc/systemd/system/joinery-host-converger.path"
}
reset
bare_site jay
converger_unit jay
out="$(run_nodocker jay)"; rc=$?
chk "J: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED jay$')|$rc" "1|0"
chk "J: the converger's service, timer and path go" "$(ls "$T/fs/etc/systemd/system" | grep -c joinery-host-converger)" "0"
chk "J: stopped and disabled first, then systemd reloaded" \
    "$(logged 'systemctl stop joinery-host-converger.timer joinery-host-converger.path joinery-host-converger.service'):$(logged 'systemctl disable joinery-host-converger.timer joinery-host-converger.path'):$(logged 'systemctl daemon-reload')" "1:1:1"
chk "J: with no support bundle here, it says how the machine's converger comes" "$(echo "$out" | grep -c "fetches once it starts with no site")" "1"

reset
bare_site jay
converger_unit jay
mkdir -p "$T/fs/opt/joinery-agent/tree/maintenance_scripts/install_tools"
printf '#!/bin/bash\necho "machine-converger $*" >> "%s/log"\n' "$D" > "$T/fs/opt/joinery-agent/tree/maintenance_scripts/install_tools/install_host_converger.sh"
out="$(run_nodocker jay)"; rc=$?
chk "J: the support bundle's converger is installed for the machine" "$(logged "^machine-converger --machine $T/fs/opt/joinery-agent/tree\$")" "1"

reset
bare_site jay
converger_unit jay_other
mkdir -p "$T/fs/etc/cron.d"
printf '* * * * * root /bin/bash /usr/local/sbin/joinery-host-converger --when-changed jay /var/www/html/jay >> /var/www/html/jay/logs/host_converger.log 2>&1\n' \
    > "$T/fs/etc/cron.d/joinery-host-converger"
out="$(run_nodocker jay)"; rc=$?
chk "J: a converger for another site is kept" "$(there /etc/systemd/system/joinery-host-converger.service):$(grep -c jay_other "$T/fs/etc/systemd/system/joinery-host-converger.service")" "yes:1"
chk "J: the cron form for this site goes" "$(there /etc/cron.d/joinery-host-converger)" "no"
reset
bare_site jay
mkdir -p "$T/fs/etc/systemd/system"
printf '[Service]\nExecStart=/bin/bash /usr/local/sbin/joinery-host-converger --when-changed --machine --site-root=/opt/joinery-agent/tree\n' > "$T/fs/etc/systemd/system/joinery-host-converger.service"
out="$(run_nodocker jay)"; rc=$?
chk "J: the machine's own converger is kept" "$(there /etc/systemd/system/joinery-host-converger.service):$(logged 'stop joinery-host-converger')" "yes:0"

# --- F: a re-run where only the vhost and a suspended mark are left.
reset
mkdir -p "$T/fs/etc/joinery/sites/baz"
touch "$T/fs/etc/joinery/sites/baz/suspended"
echo "x" > "$T/fs/etc/apache2/sites-available/baz.conf"
out="$(run baz)"
chk "F: suspended mark cleared on the bare path" "$(there /etc/joinery/sites/baz/suspended)" "no"

# --- F2: a quiet bare-metal site: held/ is _site_state.sh's folder of its cron files.
reset
mkdir -p "$T/fs/var/www/html/quiet/public_html" "$T/fs/etc/joinery/sites/quiet/held/cron.d"
echo "DocumentRoot /var/www/html/quiet/public_html" > "$T/fs/etc/apache2/sites-available/quiet.conf"
out="$(run_nodocker quiet)"; rc=$?
chk "F2: a quiet site's removal verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED quiet$')" "1"
out="$(run_nodocker quiet)"; rc=$?
chk "F2: and a re-run reports nothing to remove" "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING quiet$')|$rc" "1|0"

# --- F3: a Docker host re-run after the container went: only the proxy vhost is
# --- left. Still the proxy: no host database dropped, no test twin taken.
reset
container_site getjoinery_test
in_use getjoinery_test
mkdir -p "$T/fs/var/www/html/getjoinery/logs"
printf '<VirtualHost *:80>\n    ProxyPass / http://127.0.0.1:8080/\n</VirtualHost>\n' > "$T/fs/etc/apache2/sites-available/getjoinery.conf"
out="$(run getjoinery)"; rc=$?
chk "F3: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED getjoinery$')" "1"
chk "F3: no database dropped" "$(logged '^dropdb')" "0"
chk "F3: says it removed the proxy" "$(echo "$out" | grep -c "Removing the container's proxy")" "1"

# --- F4: only the records are left, by a removal that did not take them: a
# --- re-run clears them, and those of a site that is still here stay.
reset
bare_site mow_test other.example
records mow mow_test
out="$(run_nodocker mow)"; rc=$?
chk "F4: nothing else to remove, and the records go" \
    "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING mow$')|$rc|$(kept_records mow)" "1|0|0"
chk "F4: the records of a site still here stay" "$(kept_records mow_test)" "2"

# --- F5: a record that cannot be removed: the site is not verified gone.
reset
container_site rye
records rye
printf '#!/bin/bash\ncase "$*" in *.rendered) exit 1 ;; esac\nexec %s "$@"\n' "$(command -v rm)" > "$BIN/rm"
chmod +x "$BIN/rm"
out="$(run rye)"; rc=$?
rm -f "$BIN/rm"
chk "F5: the verdict names it" \
    "$(echo "$out" | grep -c 'Record of its virtual host still present: .*/\.rye\.conf\.rendered$')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY rye$')|$rc" "1|1|1"

# --- F6: a removal that stops before the vhost goes keeps the records beside
# --- it: the vhost still there is still compared with what was last written.
reset
container_site oat
records oat
printf '#!/bin/bash\ncase "$*" in *html/oat) exit 1 ;; esac\nexec %s "$@"\n' "$(command -v rm)" > "$BIN/rm"
chmod +x "$BIN/rm"
out="$(run oat)"; rc=$?
rm -f "$BIN/rm"
chk "F6: stopped part way, the vhost and its records stay" \
    "$rc|$(there /etc/apache2/sites-available/oat.conf)|$(kept_records oat)" "1|yes|2"

# --- C3: Docker's socket is there but no docker command on this PATH: refuse.
reset
container_site getjoinery
mkdir -p "$T/fs/var/run"
python3 -c "import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])" "$T/fs/var/run/docker.sock"
out="$(run_nodocker getjoinery)"; rc=$?
chk "C3: refuses (exit 1)" "$rc" "1"
chk "C3: proxy vhost kept" "$(there /etc/apache2/sites-available/getjoinery.conf)" "yes"

# --- I: a container install.sh did not make is refused before anything goes.
# The host's restrictions, read-only, are a mount install.sh gives every site on
# a host that has them (specs/host_restrictions.md): that exact bind is ours; the
# same directory writable, or another source at its path, is not.
for case in image bind foreign rollback restrictions restrictions_rw restrictions_elsewhere; do
    reset
    container_site handmade
    case "$case" in
        image)    echo "postgres:16" > "$D/image_handmade" ;;
        bind)     printf 'bind::/srv/handmade-data ' >> "$D/mounts_handmade" ;;
        foreign)  printf 'volume:getjoinery_orgs_postgres:/var/lib/docker/volumes/getjoinery_orgs_postgres/_data ' >> "$D/mounts_handmade" ;;
        rollback) echo "joinery-handmade:pre-rebase-pg16" > "$D/image_handmade" ;;
        restrictions)           printf 'bind::%s/etc/joinery/host_restrictions:/etc/joinery/host_restrictions:false ' "$T/fs" >> "$D/mounts_handmade" ;;
        restrictions_rw)        printf 'bind::%s/etc/joinery/host_restrictions:/etc/joinery/host_restrictions:true ' "$T/fs" >> "$D/mounts_handmade" ;;
        restrictions_elsewhere) printf 'bind::/srv/handmade-rules:/etc/joinery/host_restrictions:false ' >> "$D/mounts_handmade" ;;
    esac
    out="$(run handmade)"; rc=$?
    if [ "$case" = rollback ]; then
        chk "I: a container on its rolled-back pre-rebase image is still ours" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED handmade$')" "1"
    elif [ "$case" = restrictions ]; then
        chk "I: a container with the host's restrictions mounted read-only is still ours" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED handmade$')" "1"
    else
        chk "I: $case: refused (exit 1)" "$rc" "1"
        chk "I: $case: says it is not install.sh's" "$(echo "$out" | grep -c "is not one install.sh made")" "1"
        chk "I: $case: container, volumes and vhost untouched" \
            "$(grep -cxF handmade "$D/containers")|$(grep -c '^handmade_' "$D/volumes" | tr -d ' ')|$(there /etc/apache2/sites-available/handmade.conf)" "1|17|yes"
        chk "I: $case: nothing was stopped or removed" "$(grep -cE '^(stop|rm|volume rm|network rm|rmi) ' "$D/log")" "0"
    fi
done

# --- G: nothing left at all, with a stale held mark: idempotent and cleared.
reset
mkdir -p "$T/fs/etc/joinery/sites/qux"
touch "$T/fs/etc/joinery/sites/qux/held"
out="$(run qux)"; rc=$?
chk "G: REMOVE_ACCOUNT_NOTHING" "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING qux$')" "1"
chk "G: exit 0" "$rc" "0"
chk "G: held mark cleared" "$(there /etc/joinery/sites/qux/held)" "no"

# --- H: names that are not a site name are refused before anything is composed.
reset
for bad in '../foo' 'get.oinery' '' 'UPPER' '_lead'; do
    out="$(run "$bad")"; rc=$?
    chk "H: '$bad' refused" "$rc" "1"
done
chk "H: nothing was called" "$(wc -l < "$D/log" | tr -d ' ')" "0"

# --- P: a site on the site container engine (specs/site_container_engine.md
# --- WP3). Its image reads back as localhost/joinery-<site>; the engine has no
# --- daemon, so its view is trusted only with the data root mounted; and no
# --- call reaches docker.
mkdir -p "$T/install_tools"; cp "$ROOT/maintenance_scripts/install_tools/_site_engine.sh" "$T/install_tools/"
# The same stub, answering as podman, whose rmi finds a localhost/ image by its bare name.
awk '/"rmi "\*\)/ { print "    \"rmi \"*)        n=\"$2\"; has images \"$n\" || n=\"localhost/$n\"; has images \"$n\" && drop images \"$n\" ;;"; next } { print }' "$BIN/docker" > "$BIN/podman"
printf '#!/bin/bash\necho "docker $*" >> "%s/direct"\nexit 1\n' "$T" > "$BIN/docker"
chmod +x "$BIN/podman" "$BIN/docker"
prun() { PATH="$BIN:$PATH" JOINERY_SITE_ENGINE_KIND=podman REMOVE_ACCOUNT_ROOT="$T/fs" REMOVE_ACCOUNT_DATA_ROOT="$1" bash "$RUN/remove_account.sh" "$2" -y 2>&1; }
podman_site() {
    container_site "$1"
    echo "localhost/joinery-$1:latest" > "$D/image_$1"
    grep -vxF "joinery-$1:latest" "$D/images" > "$D/images.new"; mv "$D/images.new" "$D/images"
    echo "localhost/joinery-$1:latest" >> "$D/images"
    echo "idblock=3" >> "$T/fs/etc/joinery/sites/$1/run_spec"
}
reset; podman_site getjoinery
out="$(prun "$T/fs/srv/joinery" getjoinery)"; rc=$?
chk "P: the data root not mounted: refused (exit 1)" "$rc" "1"
chk "P:   saying the data root is not mounted" "$(echo "$out" | grep -c 'the data root is not mounted')" "1"
chk "P:   before the engine was asked anything" "$(wc -l < "$D/log" | tr -d ' ')" "0"
chk "P:   container, volumes and vhost untouched" \
    "$(grep -cxF getjoinery "$D/containers")|$(grep -c '^getjoinery_' "$D/volumes" | tr -d ' ')|$(there /etc/apache2/sites-available/getjoinery.conf)" "1|17|yes"
reset; podman_site getjoinery
out="$(prun / getjoinery)"; rc=$?
chk "P: mounted: a site whose image reads back as localhost/joinery-getjoinery is ours, and verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED getjoinery$')" "1"
chk "P:   its container, volumes and network gone" "$(grep -cxF getjoinery "$D/containers")|$(grep -c '^getjoinery_' "$D/volumes" | tr -d ' ')|$(grep -cxF getjoinery_net "$D/networks")" "0|0|0"
chk "P:   its image gone" "$(grep -c 'joinery-getjoinery:' "$D/images")" "0"
chk "P:   nothing reached docker" "$([ -s "$T/direct" ] && cat "$T/direct" || echo none)" "none"
chk "P:   verified gone: no claim keeps its id block" "$(there /etc/joinery/sites/getjoinery/idblock)" "no"
# A volume that will not go: the site's id block stays claimed, so no new site
# is given the ids that own it (reviewer2 R4).
reset; podman_site getjoinery; in_use getjoinery
out="$(prun / getjoinery)"; rc=$?
chk "P: volumes left: the removal is not verified" "$rc|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY getjoinery$')" "1|1"
chk "P:   and its id block is kept, claimed, and said" \
    "$(cat "$T/fs/etc/joinery/sites/getjoinery/idblock" 2>/dev/null)|$(echo "$out" | grep -c 'id block 3 is kept')|$(there /etc/joinery/sites/getjoinery/run_spec)" "3|1|no"
: > "$D/in_use"
out="$(prun / getjoinery)"; rc=$?
claim_at="$(grep -n 'printf .%s\\n. "\$SITE_IDBLOCK" > "\$SITES_STATE/\$SITE_NAME/idblock"' "$SCRIPT" | head -1 | cut -d: -f1)"
removal_at="$(grep -n '^    clear_site_marks$' "$SCRIPT" | sed -n 2p | cut -d: -f1)"
chk "P:   the claim is written before the first removal step clears the run spec (reviewer2 S1)" \
    "$([ -n "$claim_at" ] && [ -n "$removal_at" ] && [ "$claim_at" -lt "$removal_at" ] && echo yes)" "yes"
chk "P:   a later run that takes them verifies, and the claim goes (the block read back from it)" \
    "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED getjoinery$')|$(there /etc/joinery/sites/getjoinery/idblock)" "1|no"

# --- Q: the plugins' host removers run first (specs/plugin_host_removal.md WP2).
# --- A stub of the host runner's --remove-site mode beside the script's tree
# --- records how it was called, whether the caller's lock was held on 9 and
# --- whether the config and the tree were still there, and answers as
# --- $D/removers (its transcript) and $D/removers_rc (its exit) say.
mkdir -p "$T/install_tools"
cat > "$T/install_tools/_plugin_installers_start.sh" <<STUB
#!/bin/bash
D="$D"
echo "runner \$*" >> "\$D/log"
echo "runner-pw=\${PGPASSWORD:-}" >> "\$D/log"
[ "\$1" = "--remove-site" ] || { echo "stub: not --remove-site"; exit 2; }
root="\$3"; lock="\$root/cache/host_installers.lock"; held=no
if [ -f "\$lock" ]; then
    exec 8< "\$lock"
    if ! flock -n 8 2>/dev/null && [ /dev/fd/9 -ef "\$lock" ]; then held=yes; fi
    exec 8<&-
fi
echo "runner-saw lock-held=\$held config=\$([ -f "\$root/config/Globalvars_site.php" ] && echo yes || echo no) tree=\$([ -d "\$root/public_html" ] && echo yes || echo no)" >> "\$D/log"
if [ -f "\$D/removers" ]; then cat "\$D/removers"; exit "\$(cat "\$D/removers_rc")"; fi
echo "plugin removers: every declared remover finished"; exit 0
STUB
chmod +x "$T/install_tools/_plugin_installers_start.sh"
reset
bare_site gee
printf 'gee\ntest_gee\npostgres\n' > "$D/databases"
printf 'plugin removers: mailbox: running provisioning/remove_email.sh\nDROP ROLE refused: role iemap_gee is still granted in database gee_copy\nplugin removers: mailbox: left something behind (exit 1)\nplugin removers: office_editor: ok\nplugin removers: machine state left behind by: mailbox\n' > "$D/removers"
echo 1 > "$D/removers_rc"
out="$(PGPASSWORD=old-admin-pw run_nodocker gee)"; rc=$?
chk "Q: the runner is told --remove-site, the site name and the site root" "$(grep -c "^runner --remove-site gee $T/fs/var/www/html/gee\$" "$D/log")" "1"
chk "Q: under the removal's lock, with the config and the tree still there" "$(grep -c '^runner-saw lock-held=yes config=yes tree=yes$' "$D/log")" "1"
chk "Q: handed the postgres password the removal resolved (a machine not yet on peer), as PGPASSWORD (reviewer2 F3)" "$(grep -c '^runner-pw=old-admin-pw$' "$D/log")|$(grep -c 's3cret-gee' "$D/log")" "1|0"
chk "Q: the removers' transcript is in the removal's" "$(echo "$out" | grep -c '^DROP ROLE refused: role iemap_gee is still granted in database gee_copy$')" "1"
chk "Q: and runs before the tree goes" "$([ "$(echo "$out" | grep -n '^Running the plugins. host removers' | cut -d: -f1)" -lt "$(echo "$out" | grep -n '^Removing website directories' | cut -d: -f1)" ] && echo yes)" "yes"
chk "Q: the removal goes on: the tree and the databases go" "$(there /var/www/html/gee)|$(grep -cxF gee "$D/databases")" "no|0"
chk "Q: the plugin that left something is a leftover, and the verdict fails" \
    "$(echo "$out" | grep -c '^  - plugin mailbox left machine state behind; see its lines above$')|$(echo "$out" | grep -c '^  - plugin office_editor')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY gee$')|$rc" "1|0|1|1"
# Every remover finishing: the removal verifies.
reset
bare_site gee
printf 'gee\npostgres\n' > "$D/databases"
out="$(run_nodocker gee)"; rc=$?
chk "Q2: with every remover finishing the removal verifies" "$(echo "$out" | grep -c '^plugin removers: every declared remover finished$')|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED gee$')|$rc" "1|1|0"
# The mode refused (exit 2): said as a leftover in the mode's words.
reset
bare_site gee
printf 'gee\npostgres\n' > "$D/databases"
printf 'plugin removers: the host runner lock /x/cache/host_installers.lock is not held by a caller of this run - refused, nothing ran\n' > "$D/removers"
echo 2 > "$D/removers_rc"
mkdir -p "$T/fs/etc/joinery/new-site"; touch "$T/fs/etc/joinery/new-site/gee"
out="$(run_nodocker gee)"; rc=$?
chk "Q3: while something is left, the mark of an unfinished install stays" "$(there /etc/joinery/new-site/gee)" "yes"
chk "Q3: a mode that refused is a leftover naming its reason" \
    "$(echo "$out" | grep -c "^  - the plugins' removers did not run: the host runner lock /x/cache/host_installers.lock is not held by a caller of this run - refused, nothing ran\$")|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY gee$')" "1|1"
# A re-run after a removal that stopped part way: only the database is left,
# the config is gone, so the removers cannot run; said, no leftover.
reset
printf 'gee\npostgres\n' > "$D/databases"
out="$(run_nodocker gee)"; rc=$?
chk "Q4: with the config already gone the removers are not run, said, and the removal verifies" \
    "$(grep -c '^runner ' "$D/log")|$(echo "$out" | grep -c "^The plugins' host removers cannot run: .*/gee/config/Globalvars_site.php is gone (a removal that stopped part way), and nothing a remover could do is left.\$")|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED gee$')|$rc" "0|1|1|0"
# A container site behind its proxy on the host runs no remover.
reset; podman_site foo
out="$(prun / foo)"; rc=$?
chk "Q5: a container site's removal takes its container and runs no remover" \
    "$(grep -cxF foo "$D/containers")|$(grep -c '^runner ' "$D/log")|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED foo$')" "0|0|1"
# The runner not beside the script: a warning, and the removal verifies.
rm -f "$T/install_tools/_plugin_installers_start.sh"
reset
bare_site gee
printf 'gee\npostgres\n' > "$D/databases"
out="$(run_nodocker gee)"; rc=$?
chk "Q6: without the runner beside it the removal warns and verifies" "$(echo "$out" | grep -c 'is not beside this script, so the plugins. machine state was not taken off')|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED gee$')" "1|1"
# Source order: the call sits after the lock is held and before the tree goes.
line_of() { grep -n -- "$1" "$SCRIPT" | head -1 | cut -d: -f1; }
chk "Q7: the removers run after the lock is held and before the website directories go" \
    "$([ "$(line_of 'hold_host_runner_lock "$SITE_NAME"')" -lt "$(line_of '^            run_plugin_removers "$SITE_NAME" "$SITE_ROOT"')" ] && [ "$(line_of 'run_plugin_removers "${SITE_NAME}_test"')" -lt "$(line_of '^    echo "Removing website directories..."$')" ] && echo yes)" "yes"

# --- R: what core's host installers wrote for a bare-metal site outside its
# --- tree goes with it, and with its own test site: the scheduled-task cron
# --- entry, the log rotation, the mail-unlock service, root's records.
host_files() {  # SITE
    mkdir -p "$T/fs/etc/cron.d" "$T/fs/etc/logrotate.d" "$T/fs/etc/tmpfiles.d" "$T/fs/etc/systemd/system" "$T/fs/etc/joinery-unseal/$1" \
        "$T/fs/var/lib/joinery-unseal/$1" "$T/fs/run/joinery-unseal/$1" "$T/fs/var/lib/joinery/sites/$1" "$T/fs/var/log/joinery"
    echo "* * * * * www-data php /var/www/html/$1/public_html/utils/process_scheduled_tasks.php" > "$T/fs/etc/cron.d/joinery-$1"
    echo "/var/www/html/$1/logs/error.log {" > "$T/fs/etc/logrotate.d/joinery-$1"
    echo "[Service]" > "$T/fs/etc/systemd/system/joinery-unseal-$1.service"
    touch "$T/fs/etc/tmpfiles.d/joinery-unseal-$1.conf" "$T/fs/etc/joinery-unseal/$1/installed" "$T/fs/var/lib/joinery-unseal/$1/launch" \
        "$T/fs/run/joinery-unseal/$1.hold" "$T/fs/var/log/joinery-unseal-$1.log" "$T/fs/var/log/joinery/host_converger.$1.log"
}
named_after() { find "$T/fs/etc" "$T/fs/var/lib" "$T/fs/var/log" "$T/fs/run" -mindepth 1 \( -name "joinery-$1" -o -name "joinery-unseal-$1.*" -o -name "$1" -o -name "$1.hold" -o -name "*.$1.log" \) 2>/dev/null | wc -l | tr -d ' '; }
cat > "$T/install_tools/_plugin_installers_start.sh" <<STUB
#!/bin/bash
root="\$3"; lock="\$root/cache/host_installers.lock"; held=no
if [ -f "\$lock" ]; then
    exec 8< "\$lock"
    if ! flock -n 8 2>/dev/null && [ /dev/fd/9 -ef "\$lock" ]; then held=yes; fi
    exec 8<&-
fi
echo "runner \$2 lock-held=\$held tree=\$([ -d "\$root/public_html" ] && echo yes || echo no) cron=\$([ -e "$T/fs/etc/cron.d/joinery-\$2" ] && echo yes || echo no)" >> "$D/log"
if [ "\$2" = kay_test ] && [ -f "$D/removers" ]; then cat "$D/removers"; exit 1; fi
echo "plugin removers: every declared remover finished"; exit 0
STUB
reset
for k in kay kay_test; do bare_site "$k"; host_files "$k"; done
rm -f "$T/fs/etc/apache2/sites-available/kay_test.conf"   # the site's own test site, not another site
host_files kayak
printf 'kay\nkay_test\npostgres\n' > "$D/databases"
chk "R: before, each has its files" "$(named_after kay)|$(named_after kay_test)|$(named_after kayak)" "11|11|11"
out="$(run_nodocker kay)"; rc=$?
chk "R: verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "1|0"
chk "R: nothing of the site or its test site is left outside the tree; another site keeps all of its" \
    "$(named_after kay)|$(named_after kay_test)|$(named_after kayak)" "0|0|11"
chk "R: each mail-unlock service is stopped and disabled, no other's" \
    "$(logged 'systemctl disable --now joinery-unseal-kay.service')|$(logged 'systemctl disable --now joinery-unseal-kay_test.service')|$(logged 'joinery-unseal-kayak')" "1|1|0"
chk "R: the plugins' removers run for the site and for its test site, each under its own lock, before its tree goes and with its scheduled tasks stopped" \
    "$(grep '^runner ' "$D/log" | tr '\n' '|')" "runner kay lock-held=yes tree=yes cron=no|runner kay_test lock-held=yes tree=yes cron=no|"
reset
for k in kay kay_test; do bare_site "$k"; done
rm -f "$T/fs/etc/apache2/sites-available/kay_test.conf"
printf 'plugin removers: mailbox: left something behind (exit 1)\n' > "$D/removers"
printf 'kay\nkay_test\npostgres\n' > "$D/databases"
out="$(run_nodocker kay)"; rc=$?
chk "R2: what a plugin left of the test site is named as the test site's" \
    "$(echo "$out" | grep -c '^  - plugin mailbox of its test site left machine state behind; see its lines above$')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY kay$')|$rc" "1|1|1"
# A site named as one of the platform's own cron entries is: joinery-agent is the agent's.
reset
bare_site agent
mkdir -p "$T/fs/etc/cron.d"; echo "* * * * * root /usr/local/bin/joinery-agent keepalive" > "$T/fs/etc/cron.d/joinery-agent"
printf 'agent\npostgres\n' > "$D/databases"
out="$(run_nodocker agent)"; rc=$?
chk "R3: a file of that name that is not the site's stays, and is no leftover" "$(there /etc/cron.d/joinery-agent)|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED agent$')|$rc" "yes|1|0"
# A service that does not stop keeps its files, and the verdict names it.
reset
bare_site kay; host_files kay
printf 'kay\npostgres\n' > "$D/databases"
touch "$D/stopfail"
out="$(run_nodocker kay)"; rc=$?
chk "R4: a mail-unlock service that does not stop is named, and the rest goes" \
    "$(echo "$out" | grep -c '^  - Still on the machine: .*/etc/systemd/system/joinery-unseal-kay.service$')|$(there /etc/cron.d/joinery-kay)|$(there /var/www/html/kay)|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY kay$')|$rc" "1|no|no|1|1"
out="$(run_nodocker kay)"; rc=$?
chk "R5: run again with nothing else left of the site, it still does not verify" \
    "$(echo "$out" | grep -c "^Only files outside the tree of 'kay' were found")|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY kay$')|$(echo "$out" | grep -c 'REMOVE_ACCOUNT_NOTHING\|DECOMMISSION_VERIFIED')|$rc" "1|1|0|1"
rm -f "$D/stopfail"
out="$(run_nodocker kay)"; rc=$?
chk "R5: and once the service stops, the rest goes and it verifies" "$(named_after kay)|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "0|1|0"
out="$(run_nodocker kay)"; rc=$?
chk "R5: after which nothing of it is found" "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING kay$')|$rc" "1|0"
# Nothing is left but, perhaps, the database: PostgreSQL does not answer.
reset
printf 'kay\npostgres\n' > "$D/databases"; touch "$D/pgdown"; mkdir -p "$T/fs/etc/postgresql/18/main"
mkdir -p "$T/fs/etc/joinery/new-site"; touch "$T/fs/etc/joinery/new-site/kay"
out="$(run_nodocker kay)"; rc=$?
chk "R10: PostgreSQL does not answer: not verified, saying so with its words, and nothing removed" \
    "$(echo "$out" | grep -c 'its database may still be on this machine')|$(echo "$out" | grep -c 'fe_sendauth: no password supplied')|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY kay$')|$(echo "$out" | grep -c 'REMOVE_ACCOUNT_NOTHING\|DECOMMISSION_VERIFIED')|$(there /etc/joinery/new-site/kay)|$rc" "1|1|1|0|yes|1"
rm -f "$T/fs/etc/joinery/new-site/kay"; host_files kay
out="$(run_nodocker kay)"; rc=$?
chk "R10: the same with files of it left: they go, and it still does not verify" \
    "$(named_after kay)|$(echo "$out" | grep -c '^DECOMMISSION_FAILED_VERIFY kay$')|$(grep -cxF kay "$D/databases")|$rc" "0|1|1|1"
rm -f "$D/pgdown"
out="$(run_nodocker kay)"; rc=$?
chk "R10: and once it answers, the database goes and it verifies" "$(grep -cxF kay "$D/databases")|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "0|1|0"
reset
printf 'kay\npostgres\n' > "$D/databases"; touch "$D/pgwarn" "$D/pgdown"; mkdir -p "$T/fs/etc/postgresql/18/main"
out="$(run_nodocker kay)"; rc=$?
chk "R10: a server that warns and then fails: the failure is what is said" \
    "$(echo "$out" | grep -c '^  psql: error: .*fe_sendauth')|$(echo "$out" | grep -c 'collation')|$rc" "1|0|1"
rm -f "$D/pgdown"
out="$(run_nodocker kay)"; rc=$?
chk "R10: a server that warns and answers: the database is found, goes, and it verifies" \
    "$(grep -cxF kay "$D/databases")|$(echo "$out" | grep -c '^Removed database: kay$')|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "0|1|1|0"
reset
touch "$D/pgdown"
out="$(run_nodocker kay)"; rc=$?
chk "R10: a machine with the psql client and no PostgreSQL server still verifies" "$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "1|0"
# A test site's files alone, its tree gone; and a live site named like one, with no vhost.
reset
host_files kay_test
out="$(run_nodocker kay)"; rc=$?
chk "R6: files left of its test site alone go" "$(named_after kay_test)|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "0|1|0"
reset
bare_site kay_test; host_files kay_test
rm -f "$T/fs/etc/apache2/sites-available/kay_test.conf"
out="$(run_nodocker kay)"; rc=$?
chk "R6: removing a site that was never here leaves a live one named like its test site" \
    "$(echo "$out" | grep -c '^REMOVE_ACCOUNT_NOTHING kay$')|$(there /var/www/html/kay_test/public_html)|$(named_after kay_test)|$rc" "1|yes|11|0"
# A container site: files of an older site of its name on the machine do not make it a bare-metal one.
reset; podman_site foo; host_files foo
rm -rf "$T/fs/etc/apache2/sites-available/foo.conf" "$T/fs/var/www/html/foo"
printf 'foo\npostgres\n' > "$D/databases"
out="$(prun / foo)"; rc=$?
chk "R7: a container site's removal takes its container, and no database or file of the machine's own" \
    "$(grep -cxF foo "$D/containers")|$(logged '^dropdb')|$(grep -cxF foo "$D/databases")|$(named_after foo)|$(echo "$out" | grep -c '^Only files outside')|$rc" "0|0|1|11|0|0"
# The site 'shop' and the site 'unseal-shop': /etc/cron.d/joinery-unseal-shop is either's.
reset
bare_site shop; host_files shop; bare_site unseal-shop; host_files unseal-shop
printf 'shop\nunseal-shop\npostgres\n' > "$D/databases"
out="$(run_nodocker shop)"; rc=$?
chk "R8: the scheduled tasks of a site 'unseal-shop' stay when 'shop' goes" \
    "$(grep -c 'html/unseal-shop/' "$T/fs/etc/cron.d/joinery-unseal-shop")|$(named_after unseal-shop)|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED shop$')|$rc" "1|11|1|0"
echo "* * * * * root /var/lib/joinery-unseal/unseal-shop/launch keepalive unseal-shop" > "$T/fs/etc/cron.d/joinery-unseal-unseal-shop"
out="$(run_nodocker unseal-shop)"; rc=$?
chk "R8: and a mail-unlock keepalive goes with its own site" "$(there /etc/cron.d/joinery-unseal-unseal-shop)|$(there /etc/cron.d/joinery-unseal-shop)|$rc" "no|no|0"
# The machine's converger was last run for the test site.
reset
for k in kay kay_test; do bare_site "$k"; done
rm -f "$T/fs/etc/apache2/sites-available/kay_test.conf"
converger_unit kay_test
printf 'kay\nkay_test\npostgres\n' > "$D/databases"
out="$(run_nodocker kay)"; rc=$?
chk "R9: the machine's converger goes when it runs for the test site" \
    "$(ls "$T/fs/etc/systemd/system" | grep -c joinery-host-converger)|$(echo "$out" | grep -c '^DECOMMISSION_VERIFIED kay$')|$rc" "0|1|0"

rm -rf "${T:?}"

echo "== Behavioral (root + Docker required) =="

can_docker=no
if [ "$(id -u)" = "0" ] && command -v docker >/dev/null 2>&1 && docker ps >/dev/null 2>&1; then
    can_docker=yes
fi

if [ "$can_docker" != "yes" ]; then
    echo "  SKIP: build-and-remove cycle needs root and a usable Docker daemon."
    echo "        Runs on a Docker host; this box has neither, so only the static"
    echo "        contract above was exercised. (Not counted as pass or fail.)"
else
    IMG="$(docker images --format '{{.Repository}}:{{.Tag}}' | grep -v '<none>' | head -1)"
    if [ -z "$IMG" ]; then
        echo "  SKIP: no local Docker image available to build a fixture container."
    else
        FIX="jygaterm_${RANDOM}_${RANDOM}"
        # Guard: never touch a real site name.
        if grep -qx "$FIX" < <(docker ps -a --format '{{.Names}}') || [ -d "/var/www/html/$FIX" ]; then
            echo "  FAIL: fixture name $FIX unexpectedly already exists; aborting"
            failed=$((failed+1))
        else
            # Shaped like one of install.sh's: its own image name, its own volume.
            docker volume create "${FIX}_postgres" >/dev/null 2>&1
            docker tag "$IMG" "joinery-${FIX}:latest" >/dev/null 2>&1
            docker run -d --name "$FIX" -v "${FIX}_postgres:/fixture" "joinery-${FIX}:latest" sh -c 'sleep 300' >/dev/null 2>&1 \
                || docker run -d --name "$FIX" -v "${FIX}_postgres:/fixture" "joinery-${FIX}:latest" >/dev/null 2>&1

            out="$(bash "$SCRIPT" "$FIX" -y 2>&1)"
            grep -q "REMOVE_ACCOUNT_OK" <<< "$out" && m=yes || m=no
            chk "removal prints REMOVE_ACCOUNT_OK" "$m" "yes"

            grep -qx "$FIX" < <(docker ps -a --format '{{.Names}}') && stillc=yes || stillc=no
            chk "container is gone after removal" "$stillc" "no"
            grep -q "^${FIX}_" < <(docker volume ls --format '{{.Name}}') && stillv=yes || stillv=no
            chk "the \${site}_ volume is gone after removal" "$stillv" "no"

            # Idempotent re-run: nothing left → REMOVE_ACCOUNT_NOTHING, exit 0.
            out2="$(bash "$SCRIPT" "$FIX" -y 2>&1)"; rc=$?
            grep -q "REMOVE_ACCOUNT_NOTHING" <<< "$out2" && n=yes || n=no
            chk "a second run reports REMOVE_ACCOUNT_NOTHING" "$n" "yes"
            chk "a second run exits 0 (idempotent)" "$rc" "0"

            # Belt-and-suspenders cleanup in case the script left anything.
            docker rm -f "$FIX" >/dev/null 2>&1 || true
            docker volume rm "${FIX}_postgres" >/dev/null 2>&1 || true
            docker rmi "joinery-${FIX}:latest" >/dev/null 2>&1 || true
        fi
    fi
fi

echo "RESULT: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
