#!/bin/bash
# @joinery-test
# name: site_housekeeping
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/site_housekeeping.sh, maintenance_scripts/install_tools/_kept_manifest.sh]
#
# site_housekeeping.sh writes the site's logrotate file and, on bare metal, its
# cron entry - each only when ABSENT, so an owner's edit survives every
# converge and moving a file aside is the reset. The exceptions are the
# platform's own earlier renderings: the logrotate file from before it rotated
# access.log, and the one that ran as group user1 (a group no new server has),
# are rewritten from the template, and the cron entry
# that ran every 15 or every 5 minutes is rewritten to every minute
# (specs/agent_recipes_and_vocabulary.md, Host files). In a container it keeps
# the release manifest at the site root the one the code matches, with a copy on
# the config volume (B21). It gives each log the site and its test site write back
# to www-data, the user rotation runs as. Driven unprivileged against a fixture /etc through
# JOINERY_SITE_HOUSEKEEPING_ROOT.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/install_tools/site_housekeeping.sh"
RUNNER="$ROOT/maintenance_scripts/install_tools/_plugin_installers_start.sh"
INIT="$ROOT/maintenance_scripts/install_tools/_site_init.sh"
T=$(mktemp -d)
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
if [ "$(id -u)" = "0" ]; then echo "  SKIP: this gate runs unprivileged"; exit 0; fi

R="$T/fs"; mkdir -p "$R/etc/logrotate.d" "$R/etc/cron.d"
SITE="$T/html/mysite"; mkdir -p "$SITE"

echo "=== Absent: both written ==="
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" mysite "$SITE" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "logrotate rendered for this site's root" "$(grep -c "^${SITE}/logs/error.log {" "$R/etc/logrotate.d/joinery-mysite")" "1"
chk "no placeholder left" "$(grep -c '{{SITE_ROOT}}' "$R/etc/logrotate.d/joinery-mysite")" "0"
chk "the cron entry runs the task runner every minute as www-data" "$(grep -c "^\* \* \* \* \* www-data php ${SITE}/public_html/utils/process_scheduled_tasks.php" "$R/etc/cron.d/joinery-mysite")" "1"

echo "=== Present: never touched ==="
echo "# mine" > "$R/etc/logrotate.d/joinery-mysite"
echo "# mine too" > "$R/etc/cron.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "an owner's logrotate file survives" "$(cat "$R/etc/logrotate.d/joinery-mysite")" "# mine"
chk "an owner's cron file survives" "$(cat "$R/etc/cron.d/joinery-mysite")" "# mine too"

echo "=== The earlier cron renderings (every 15 or 5 minutes) are rewritten; nothing else is ==="
EVERY="* * * * www-data php ${SITE}/public_html/utils/process_scheduled_tasks.php >> ${SITE}/logs/cron_scheduled_tasks.log 2>&1"
for every in '*/15' '*/5'; do
    RC="$T/fsc${every#*/}"; mkdir -p "$RC/etc/logrotate.d" "$RC/etc/cron.d"
    printf '%s\n' "${every} ${EVERY}" > "$RC/etc/cron.d/joinery-mysite"
    out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$RC" bash "$SCRIPT" mysite "$SITE" 2>&1)"; rc=$?
    chk "${every}: exit 0" "$rc" "0"
    chk "${every}: rewritten to every minute" "$(cat "$RC/etc/cron.d/joinery-mysite")" "* ${EVERY}"
    chk "${every}: it says so" "$(grep -c 'rewrote .*joinery-mysite: it was the earlier rendering' <<<"$out")" "1"
done
RC="$T/fscx"; mkdir -p "$RC/etc/logrotate.d" "$RC/etc/cron.d"
printf '%s\n' "*/15 * * * * www-data php ${SITE}/public_html/utils/process_scheduled_tasks.php --quiet" > "$RC/etc/cron.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$RC" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "an owner's own every-15-minutes line survives" "$(cat "$RC/etc/cron.d/joinery-mysite")" "*/15 * * * * www-data php ${SITE}/public_html/utils/process_scheduled_tasks.php --quiet"
RC="$T/fscd"; mkdir -p "$RC/etc/logrotate.d" "$RC/etc/cron.d"; touch "$RC/.dockerenv"
printf '%s\n' "*/15 ${EVERY}" > "$RC/etc/cron.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$RC" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "in a container the earlier rendering is the start command's, left alone" "$(cat "$RC/etc/cron.d/joinery-mysite")" "*/15 ${EVERY}"
RC="$T/fscn"; mkdir -p "$RC/etc/logrotate.d" "$RC/etc/cron.d"
printf '%s\n' "*/15 ${EVERY}" > "$RC/etc/cron.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$RC" bash "$SCRIPT" mysite "$SITE" 2>&1)"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$RC" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "a second run leaves the rewritten line alone" "$(grep -c 'joinery-mysite' <<<"$out")/$(cat "$RC/etc/cron.d/joinery-mysite")" "0/* ${EVERY}"

echo "=== The earlier rendering (group user1) is rewritten; nothing else is ==="
# The file every server installed from 09-23 has, byte for byte.
old_rendering() {
    cat <<OLD
# Joinery log rotation configuration
# Installed by site_housekeeping.sh — rotates Apache error logs weekly
# The $1 placeholder is replaced during installation

$1/logs/error.log {
    su www-data user1
    weekly
    rotate 2
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 20M
}

$1/logs/cron_scheduled_tasks.log {
    su www-data user1
    weekly
    rotate 4
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 10M
}

$1/logs/host_converger.log {
    weekly
    rotate 4
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 5M
}
OLD
}
R7="$T/fs7"; mkdir -p "$R7/etc/logrotate.d" "$R7/etc/cron.d"
old_rendering "$SITE" > "$R7/etc/logrotate.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R7" bash "$SCRIPT" mysite "$SITE" 2>&1)"; rc=$?
chk "it is rewritten from the template, saying so" "$rc:$(printf '%s' "$out" | grep -c 'earlier rendering')" "0:1"
chk "and runs as www-data's own group" "$(grep -c 'su www-data www-data' "$R7/etc/logrotate.d/joinery-mysite")/$(grep -c 'user1' "$R7/etc/logrotate.d/joinery-mysite")" "3/0"
chk "and the converger's log is root's, under /var/log/joinery named by site, or in a container's state volume" "$(grep -c '^/var/log/joinery/host_converger\.mysite\.log /var/lib/joinery/sites/mysite/host_converger\.log {$' "$R7/etc/logrotate.d/joinery-mysite")" "1"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R7" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "the next converge leaves it alone" "$(printf '%s' "$out" | grep -c 'rewrote')" "0"
old_rendering "$SITE" | sed 's/rotate 2$/rotate 9/' > "$R7/etc/logrotate.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R7" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "one directive changed by an owner: the file is theirs and survives" "$(grep -c 'rotate 9' "$R7/etc/logrotate.d/joinery-mysite")/$(grep -c 'user1' "$R7/etc/logrotate.d/joinery-mysite")" "1/2"
old_rendering "$T/html/othersite" > "$R7/etc/logrotate.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R7" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "the earlier rendering for another site's root is not this site's, and survives" "$(grep -c 'othersite' "$R7/etc/logrotate.d/joinery-mysite")" "4"
chk "the template runs as www-data's own group, never user1" "$(grep -c '^[[:space:]]*su www-data www-data$' "$ROOT/maintenance_scripts/install_tools/logrotate_joinery.conf")/$(grep -c 'user1' "$ROOT/maintenance_scripts/install_tools/logrotate_joinery.conf")" "3/0"

echo "=== The rendering before access.log was rotated is rewritten; nothing else is ==="
# The file every server installed from 10-04 has, byte for byte: it
# rotated error.log and the task log, and left Apache's access.log to grow.
pre_access_rendering() {
    cat <<OLD
# Joinery log rotation configuration
# Installed by site_housekeeping.sh — rotates the site's logs. Runs as www-data:www-data, the
# owner of a site's logs on every install; a group the machine lacks makes logrotate refuse the
# block and the whole logrotate.service fail.
# The $1 placeholder is replaced during installation

$1/logs/error.log {
    su www-data www-data
    weekly
    rotate 2
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 20M
}

$1/logs/cron_scheduled_tasks.log {
    su www-data www-data
    weekly
    rotate 4
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 10M
}

$1/logs/host_converger.log {
    weekly
    rotate 4
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 5M
}
OLD
}
R8="$T/fs8"; mkdir -p "$R8/etc/logrotate.d" "$R8/etc/cron.d"
pre_access_rendering "$SITE" > "$R8/etc/logrotate.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"; rc=$?
chk "it is rewritten from the template, saying so" "$rc:$(printf '%s' "$out" | grep -c "it was the platform's earlier rendering")" "0:1"
chk "and now rotates the access log" "$(grep -c "^${SITE}/logs/access.log {" "$R8/etc/logrotate.d/joinery-mysite")" "1"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "the next converge leaves it alone" "$(printf '%s' "$out" | grep -c 'rewrote')" "0"
pre_access_rendering "$SITE" | sed 's/size 20M$/size 99M/' > "$R8/etc/logrotate.d/joinery-mysite"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "one directive changed by an owner: the file is theirs and survives" "$(grep -c 'size 99M' "$R8/etc/logrotate.d/joinery-mysite")/$(grep -c 'access.log' "$R8/etc/logrotate.d/joinery-mysite")" "1/0"
# The file servers installed from 04-22 to 09-23 have (drivetest among them): no
# host_converger block, run as group user1, no access.log.
april_rendering() {
    cat <<OLD
# Joinery log rotation configuration
# Installed by _site_init.sh — rotates Apache error logs weekly
# The $1 placeholder is replaced during installation

$1/logs/error.log {
    su www-data user1
    weekly
    rotate 2
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 20M
}

$1/logs/cron_scheduled_tasks.log {
    su www-data user1
    weekly
    rotate 4
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    size 10M
}
OLD
}
april_rendering "$SITE" > "$R8/etc/logrotate.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "an older rendering still is too" "$(printf '%s' "$out" | grep -c "it was the platform's earlier rendering")/$(grep -c "^${SITE}/logs/access.log {" "$R8/etc/logrotate.d/joinery-mysite")" "1/1"
LR="$ROOT/maintenance_scripts/install_tools/logrotate_joinery.conf"
access_block="$(awk '/\/logs\/access\.log \{/ { on = 1 } on { print } on && /^}/ { on = 0 }' "$LR")"
chk "the access log is renamed, never copied (a months-old log is gigabytes)" "$(grep -c copytruncate <<<"$access_block")/$(grep -c '^[[:space:]]*create ' <<<"$access_block")" "0/1"
chk "and Apache is told to reopen it" "$(grep -c 'apache2ctl graceful' <<<"$access_block")" "1"
# logrotate, as root, refuses a block without an su line in a directory a
# group other than root can write, and a site's logs directory is www-data's,
# mode 0770. Every block in the site's logs/ runs under su; the converger's
# log is root's own file under /var/log/joinery and needs none
# (shell_command_audit D1).
chk "every block in the site's logs runs under su, and the converger block is root's" \
    "$(grep -c '^[^#[:space:]].* {$' "$LR")/$(grep -c '^[[:space:]]*su ' "$LR")/$(grep -c '^/var/log/joinery/host_converger\.{{SITENAME}}\.log /var/lib/joinery/sites/{{SITENAME}}/host_converger\.log {$' "$LR")" "4/3/1"
# The 11-07 rendering kept the converger's log in the site's logs/, under su;
# the 10-22 one had that block without su. Both are earlier renderings and
# are rewritten to the template.
site_block='{{SITE_ROOT}}/logs/host_converger.log {\n    su www-data www-data\n    weekly\n    rotate 4\n    compress\n    delaycompress\n    missingok\n    notifempty\n    copytruncate\n    size 5M\n}'
awk -v blk="$site_block" '/^\/var\/log\/joinery\/host_converger/ { on = 1; printf "%s\n", blk; next } on && /^}/ { on = 0; next } on { next } { print }' "$LR" \
    | sed -e "s|{{SITE_ROOT}}|${SITE}|g" > "$R8/etc/logrotate.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "the 11-07 rendering is rewritten, and the converger block moves to root's log" \
    "$(printf '%s' "$out" | grep -c "it was the platform's earlier rendering")/$(grep -c '/logs/host_converger\.log {' "$R8/etc/logrotate.d/joinery-mysite")/$(grep -c '^/var/log/joinery/host_converger\.mysite\.log /var/lib/joinery/sites/mysite/host_converger\.log {$' "$R8/etc/logrotate.d/joinery-mysite")" "1/0/1"
awk -v blk="$site_block" '/^\/var\/log\/joinery\/host_converger/ { on = 1; printf "%s\n", blk; next } on && /^}/ { on = 0; next } on { next } { print }' "$LR" \
    | awk '/\/logs\/host_converger\.log \{/ { on = 1 } on && /^[[:space:]]*su / { next } { print } /^}/ { on = 0 }' \
    | sed -e "s|{{SITE_ROOT}}|${SITE}|g" > "$R8/etc/logrotate.d/joinery-mysite"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"
converger_block="$(awk '/^\/var\/log\/joinery\/host_converger/ { on = 1 } on { print } on && /^}/ { on = 0 }' "$R8/etc/logrotate.d/joinery-mysite")"
chk "the 10-22 rendering is rewritten too, and its converger block is root's log" "$(printf '%s' "$out" | grep -c "it was the platform's earlier rendering")/$(grep -c '^/var/log/joinery/host_converger\.mysite\.log /var/lib/joinery/sites/mysite/host_converger\.log {$' <<<"$converger_block")" "1/1"

# The 11-08 rendering named only the host's converger log; a container's is
# in its state volume, and the block names both.
sed -e 's|^/var/log/joinery/host_converger\.{{SITENAME}}\.log .* {$|/var/log/joinery/host_converger.{{SITENAME}}.log {|' "$LR" \
    | sed -e "s|{{SITE_ROOT}}|${SITE}|g" -e "s|{{SITENAME}}|mysite|g" > "$R8/etc/logrotate.d/joinery-mysite"
chk "the 11-08 rendering names only the host's log" "$(grep -c '^/var/log/joinery/host_converger\.mysite\.log {$' "$R8/etc/logrotate.d/joinery-mysite")" "1"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R8" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "the 11-08 rendering is rewritten, and the block names the state volume's log too" \
    "$(printf '%s' "$out" | grep -c "it was the platform's earlier rendering")/$(grep -c '/var/lib/joinery/sites/mysite/host_converger\.log {$' "$R8/etc/logrotate.d/joinery-mysite")" "1/1"

echo "=== Another file already rotating the site's logs is left to do so ==="
R4="$T/fs4"; mkdir -p "$R4/etc/logrotate.d" "$R4/etc/cron.d"
printf '%s/logs/*.log {\n  weekly\n}\n' "$SITE" > "$R4/etc/logrotate.d/mysite-legacy"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R4" bash "$SCRIPT" mysite "$SITE" 2>&1)"
chk "no second rotation for the same logs" "$([ -e "$R4/etc/logrotate.d/joinery-mysite" ] && echo written || echo absent)" "absent"
chk "and it names the file that rotates them" "$(printf '%s' "$out" | grep -c 'already rotated by .*mysite-legacy')" "1"

echo "=== A container, or --no-cron: no cron entry ==="
R2="$T/fs2"; mkdir -p "$R2/etc/logrotate.d" "$R2/etc/cron.d"; touch "$R2/.dockerenv"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R2" bash "$SCRIPT" mysite "$SITE" >/dev/null 2>&1
chk "in a container the start command owns cron" "$([ -e "$R2/etc/cron.d/joinery-mysite" ] && echo written || echo absent)/$([ -e "$R2/etc/logrotate.d/joinery-mysite" ] && echo written || echo absent)" "absent/written"
R3="$T/fs3"; mkdir -p "$R3/etc/logrotate.d" "$R3/etc/cron.d"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R3" bash "$SCRIPT" --no-cron mysite "$SITE" >/dev/null 2>&1
chk "--no-cron writes no cron entry" "$([ -e "$R3/etc/cron.d/joinery-mysite" ] && echo written || echo absent)" "absent"

echo "=== A container: the release manifest the code matches is the one kept ==="
UPG="$ROOT/public_html/utils/upgrade.php"
R5="$T/fs5"; mkdir -p "$R5/etc/logrotate.d" "$R5/etc/cron.d"; touch "$R5/.dockerenv"
S5="$T/html/mfsite"; mkdir -p "$S5/public_html" "$S5/maintenance_scripts" "$S5/config"
H5="$S5/config/release_manifest"
# A release: its code in the site's volumes, its signed manifest in $2.
mf_release() {
    local v="$1" dir="$2"; mkdir -p "$dir"
    printf '%s\n' "$v" > "$S5/public_html/VERSION"; printf 'code %s\n' "$v" > "$S5/maintenance_scripts/run.sh"
    (cd "$S5" && sha256sum public_html/VERSION maintenance_scripts/run.sh) > "$dir/RELEASE_MANIFEST"
    printf 'sig %s\n' "$v" > "$dir/RELEASE_MANIFEST.sig"
}
hk5() { JOINERY_SITE_HOUSEKEEPING_ROOT="$R5" bash "$SCRIPT" mfsite "$S5" 2>&1; }
mf_release A "$T/relA"; mf_release B "$T/relB"; cp "$T/relB/RELEASE_MANIFEST"* "$S5/"
out="$(hk5)"; rc=$?
chk "first converge keeps a copy of the manifest the code matches" "$rc:$(cmp -s "$S5/RELEASE_MANIFEST" "$H5/RELEASE_MANIFEST" && cmp -s "$S5/RELEASE_MANIFEST.sig" "$H5/RELEASE_MANIFEST.sig" && echo same)" "0:same"
cp "$T/relA/RELEASE_MANIFEST"* "$S5/"   # recreated from an image built at release A
out="$(hk5)"; rc=$?
chk "a rebuilt container's older manifest is replaced by the kept one the code matches" "$rc:$(cat "$S5/RELEASE_MANIFEST.sig")" "0:sig B"
chk "and it says so" "$(printf '%s' "$out" | grep -c 'put back the release manifest the code matches')" "1"
mf_release C "$T/relC"; cp "$T/relC/RELEASE_MANIFEST"* "$S5/"   # an upgrade to C before this converge
hk5 >/dev/null; chk "after an upgrade the kept copy follows the site root" "$(cat "$H5/RELEASE_MANIFEST.sig")" "sig C"
out="$(hk5)"; chk "when the two agree nothing is said or hashed" "$(printf '%s' "$out" | grep -c 'manifest')" "0"
printf 'D\n' > "$S5/public_html/VERSION"; cp "$T/relA/RELEASE_MANIFEST"* "$S5/"   # code no release describes
out="$(hk5)"; rc=$?
chk "a pair the code matches neither of is named, and nothing is swapped in" "$rc:$(printf '%s' "$out" | grep -c 'matches neither'):$(cat "$S5/RELEASE_MANIFEST.sig"):$(cat "$H5/RELEASE_MANIFEST.sig")" "0:1:sig A:sig C"
out="$(hk5)"; chk "and it is named once, not on every converge" "$(printf '%s' "$out" | grep -c 'matches neither')" "0"
rm -f "${H5:?}/unmatched"; (umask 002; hk5) >/dev/null
out="$(umask 002; hk5)"; chk "also where new files are group-writable (the umask of a cron job)" "$(printf '%s' "$out" | grep -c 'matches neither')" "0"
echo "=== That kept copy's folder is root's own, and no link in it is followed ==="
# "root" is whoever runs the gate: a folder others may write stands for the web user's.
odd() { find "$H5" \( -not -type f -a -not -path "$H5" -o -perm /022 -o -not -uid "$(id -u)" \) | wc -l; }
mf_release C "$T/relC"; cp "$T/relA/RELEASE_MANIFEST"* "$S5/"
rm -rf "${H5:?}"; mkdir "$H5"; cp "$T/relC/RELEASE_MANIFEST"* "$H5/"; chmod 777 "$H5"; chmod 666 "$H5"/*; was="$(stat -c %i "$H5")"
exec 7>> "$H5/RELEASE_MANIFEST.sig"      # still open somewhere
out="$(hk5)"; rc=$?; echo 'added later' >&7; exec 7>&-
chk "a folder others can write is replaced by a new one, with the pair it held, which still puts the right manifest back" \
    "$rc:$(cat "$S5/RELEASE_MANIFEST.sig"):$(cat "$H5/RELEASE_MANIFEST.sig"):$(odd):$([ "$(stat -c %i "$H5")" != "$was" ] && echo new)" "0:sig C:sig C:0:new"
mkdir -p "$T/away"; echo precious > "$T/away/RELEASE_MANIFEST"; echo precious > "$T/away/RELEASE_MANIFEST.sig"
rm -rf "${H5:?}"; ln -s "$T/away" "$H5"
out="$(hk5)"; rc=$?
chk "a link in the folder's place is removed, not written through" "$rc:$(cat "$T/away/RELEASE_MANIFEST"):$([ -L "$H5" ] && echo link || cat "$H5/RELEASE_MANIFEST.sig")" "0:precious:sig C"
rm -rf "${H5:?}"; mkdir "$H5"; ln -s "$T/away/RELEASE_MANIFEST" "$H5/RELEASE_MANIFEST"; mkfifo "$H5/RELEASE_MANIFEST.sig"; mkdir "$H5/more"
out="$(timeout 60 bash -c "$(declare -f hk5); R5='$R5' SCRIPT='$SCRIPT' S5='$S5' hk5")"; rc=$?
chk "a link and a pipe under the two names are dropped, never read or written through" "$rc:$(cat "$T/away/RELEASE_MANIFEST"):$(odd):$(cat "$H5/RELEASE_MANIFEST.sig")" "0:precious:0:sig C"
printf '%s  %s\n' "$(printf '0%.0s' {1..64})" "../away/RELEASE_MANIFEST" >> "$H5/RELEASE_MANIFEST"
. "$(dirname "$SCRIPT")/_kept_manifest.sh"
kept_manifest_matches "$H5/RELEASE_MANIFEST" "$S5"; chk "a list that names a file outside the site matches nothing" "$?" "1"
chk "no half-made folder is left" "$(find "$S5/config" -name '.release_manifest.*' | wc -l)" "0"

R6="$T/fs6"; mkdir -p "$R6/etc/logrotate.d" "$R6/etc/cron.d"
S6="$T/html/diskmf"; mkdir -p "$S6/public_html" "$S6/config"; cp "$T/relA/RELEASE_MANIFEST"* "$S6/"
JOINERY_SITE_HOUSEKEEPING_ROOT="$R6" bash "$SCRIPT" diskmf "$S6" >/dev/null 2>&1
chk "on bare metal the manifest is left alone and no copy is kept" "$([ -e "$S6/config/release_manifest" ] && echo kept || echo none)" "none"
kept_at="$(grep -n "/_kept_manifest.sh')" "$UPG" | head -1 | cut -d: -f1)"
tier_at="$(grep -n "apply_result_rolled_back('deploy_tier'" "$UPG" | head -1 | cut -d: -f1)"
chk "upgrade.php keeps its copy only after the deploy tier passed" "$([ -n "$kept_at" ] && [ -n "$tier_at" ] && [ "$kept_at" -gt "$tier_at" ] && echo after || echo "kept:${kept_at:-none} tier:${tier_at:-none}")" "after"

echo "=== Logs another user owns go back to www-data (Apache recreates a missing one as root) ==="
# Unprivileged, the gate cannot hand a file to www-data, so the chown is a
# recorder; the selection is what is under test.
RL="$T/fslog"; mkdir -p "$RL/etc/logrotate.d" "$RL/etc/cron.d"
LS="$T/htmllog/mysite"; mkdir -p "$LS/logs" "$T/htmllog/mysite_test/logs" "$T/elsewhere"
echo a > "$LS/logs/error.log"; echo b > "$LS/logs/access.log.1"
echo c > "$T/htmllog/mysite_test/logs/access.log"
echo d > "$T/elsewhere/secret.log"; ln -s "$T/elsewhere/secret.log" "$LS/logs/link.log"
echo e > "$T/elsewhere/hard.log"; ln "$T/elsewhere/hard.log" "$LS/logs/hard.log"
CHOWNED="$T/chowned"; : > "$CHOWNED"
REC="$T/rec_chown.sh"; printf '#!/bin/bash\nprintf "%%s\\n" "$1" >> "%s"\n' "$CHOWNED" > "$REC"; chmod +x "$REC"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$RL" JOINERY_SITE_HOUSEKEEPING_CHOWN="$REC" bash "$SCRIPT" mysite "$LS" 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "the site's log and the test site's log, nothing else" "$(sort "$CHOWNED" | paste -sd,)" "$(printf '%s\n' "$LS/logs/error.log" "$T/htmllog/mysite_test/logs/access.log" | sort | paste -sd,)"
chk "it says so for each" "$(grep -c 'was not www-data.s - rotation could not open it' <<<"$out")" "2"
chk "_site_init.sh's test site folder is the one it looks in" "$(grep -c 'mkdir -p "/var/www/html/${SITENAME}_test/logs"' "$INIT")" "1"
chk "on the box: chown -h, a link never followed" "$(grep -c '^LOG_CHOWN=(chown -h www-data:www-data)$' "$SCRIPT")" "1"

echo "=== Refusals ==="
out="$(bash "$SCRIPT" mysite "$SITE" 2>&1)"; rc=$?
chk "not root and no fixture: skips, exit 0" "$rc:$(printf '%s' "$out" | grep -c 'not root - skipping')" "0:1"
out="$(JOINERY_SITE_HOUSEKEEPING_ROOT="$R" bash "$SCRIPT" x "$T/html/bad name" 2>&1)"; rc=$?
chk "a site name outside the pattern is refused" "$rc:$(printf '%s' "$out" | grep -c 'is not a site name')" "0:1"

echo "=== Wiring ==="
chk "it is a core installer the runner runs" "$(grep -c '^CORE_INSTALLERS=.*site_housekeeping.sh' "$RUNNER")" "1"
chk "_site_init.sh delegates to it and writes neither file itself" "$(grep -c 'bash "${SCRIPT_DIR}/site_housekeeping.sh"' "$INIT")/$(grep -c 'logrotate_joinery.conf\|CRON_LINE=' "$INIT")" "1/0"
START="$(dirname "$SCRIPT")/_site_start.sh"
left=""
for ph in $(grep -oE '\{\{[A-Z_]+\}\}' "$(dirname "$SCRIPT")/logrotate_joinery.conf" | sort -u); do
    grep 'logrotate_joinery.conf' "$START" | grep -qF "s|$ph|" || left="$left $ph"
done
chk "a container's start fills in every placeholder of the logrotate file" "$left" ""

echo
echo "site_housekeeping gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
