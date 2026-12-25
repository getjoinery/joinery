#!/bin/bash
# @joinery-test
# name: joinery_data_root
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 600
# covers: [maintenance_scripts/install_tools/joinery_data_root.sh, maintenance_scripts/install_tools/install.sh, public_html/tests/lib/joinery_data_root_rig.sh]
#
# The host's data root (specs/one_data_root.md WP1), against a scratch root
# with the system's commands stubbed: what joinery_data_root.sh writes and
# asks for, what it refuses, and when it grows (D7).
#
#   - check: 2 on a host with none; 1, with the reason, on one declared and
#     not mounted; 0 mounted as XFS with project quotas.
#   - create: refused for a size that is not one, one the root disk cannot
#     give above its reserve, a mount point that is not empty or already
#     mounted, and a device that carries anything. Otherwise the file is
#     allocated whole and formatted, recorded, given one fstab line, its
#     target, direct I/O unit and every consumer's drop-in, and mounted. Left
#     without a size, the first size is D7's; all is the whole givable disk. A device is formatted and
#     mounted by UUID.
#   - tick: keeps the units (quietly when they are right), grows the file by
#     D7's step when it is filling, grows only as far as the root disk can
#     give above its reserve, and says once when it cannot grow at all.
#   - grow SIZE: never shrinks, never takes the root disk under its reserve.
#   - the data root's own mount point (1.24): locked underneath, as a bind's
#     is, by create before the first mount, and by the first tick of a boot
#     on a host made earlier; only while it is empty: one holding files is
#     named and left.
#   - bind / unbind (WP2, D1): a path is a bind mount of its place under the
#     data root, recorded, its unit written and required by the target; a new
#     place takes the path's mode; a path holding data is refused with exit 3
#     and nothing changed; one path, one place. check fails while a recorded
#     bind is not in place and names it; tick mounts it again. unbind leaves
#     the data, and only this script's mount units are ever removed.
#   - the image stays whole: tick stops the loop device passing discards to
#     the file (Ubuntu's weekly fstrim would punch holes in it) and allocates
#     again any space one already took back.
#   - migrate (WP3, D5): refuses, naming every reason and changing nothing, a
#     symlinked folder, a cluster outside /var/lib/postgresql, a root disk that
#     cannot hold the data twice and a site that is upgrading; otherwise makes
#     the data root, stops the running consumers and cron, copies each place
#     (symlinks and modes kept), switches each path to a mount, keeps the copy
#     from before at /srv/joinery.old until a tick on a later boot, starts the
#     services again, and moves Docker's data-root by daemon.json. A move whose
#     mount fails puts every folder back and starts the services. Run again, it
#     moves only what is not moved.
#   - stop / start by hand (B17): stop stops the sockets that would start a
#     consumer before the data root (a log line through syslog.socket canceled
#     a stop), then the mount, or on an encrypted one the volume's opener;
#     records what it stopped; the tick leaves a stopped one alone; a
#     filesystem still held is started again and said; start starts it and
#     what stopped, and an encrypted one is asked for its key as at a boot.
#
# The real XFS behaviour (the loop device, online growth, project quotas) is
# the multi-tenant spec's proof on a scratch Linode; this pins the decisions.
#
# The encrypted data root has its own gate, joinery_data_root_encryption_gate.sh.

set -u
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
. "$ROOT_DIR/public_html/tests/lib/joinery_data_root_rig.sh"

echo "=== check, with no data root ==="
out="$(run check 2>&1)"; rc=$?
chk "exit 2, and says there is none" "$rc|$(grep -c 'has no data root' <<< "$out")" "2|1"
chk "status says none" "$(run status)" "data root: none on this host"

echo "=== create: refusals ==="
out="$(run create 16GB 2>&1)"; rc=$?
chk "a size that is not one" "$rc|$(grep -c "not '16GB'" <<< "$out")" "1|1"
out="$(run create 66G 2>&1)"; rc=$?
chk "a size the root disk cannot give above its reserve (65 GiB)" "$rc|$(grep -c 'under its reserve' <<< "$out")" "1|1"
mkdir -p "$T/root/srv/joinery/x"
out="$(run create 16G 2>&1)"; rc=$?
chk "a mount point that is not empty" "$rc|$(grep -c 'is not empty' <<< "$out")" "1|1"
rmdir "$T/root/srv/joinery/x"
touch "$T/stranger"
out="$(run create 16G 2>&1)"; rc=$?
chk "a mount point something else is mounted at" "$rc|$(grep -c 'already mounted' <<< "$out")" "1|1"
rm -f "$T/stranger"
mkdir -p "$T/root/dev"; : > "$T/root/dev/sdb"; touch "$T/dev_has_fs"
out="$(run create /dev/sdb 2>&1)"; rc=$?
chk "a device that carries a filesystem" "$rc|$(grep -c 'wipefs -a /dev/sdb' <<< "$out")" "1|1"
rm -f "$T/dev_has_fs"
out="$(run create 16G /dev/sdb 2>&1)"; rc=$?
chk "a device and a size together" "$rc|$(grep -c 'not both' <<< "$out")" "1|1"
chk "nothing was allocated, formatted or recorded" \
    "$(wc -l < "$LOG" | tr -d ' ')|$( [ -e "$T/root/etc/joinery/data_root" ] && echo conf || echo none)" "0|none"

echo "=== create: units that cannot be written stop it with what to run (reviewer2 N1) ==="
cp "$T/bin/systemctl" "$T/systemctl.ok"
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"; [ "$1" = daemon-reload ] && exit 1; exit 0'
out="$(run create 2>&1)"; rc=$?
chk "exit 1, the reason, and the commands to finish by hand; not mounted" \
    "$rc|$(grep -c 'daemon-reload failed' <<< "$out")|$(grep -c 'then run: systemctl daemon-reload && mount' <<< "$out")|$(grep -c '^mount ' "$LOG")" "1|1|1|0"
cp "$T/systemctl.ok" "$T/bin/systemctl"
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"

echo "=== create: a small root disk keeps room for the rest of the install ==="
figs root 25*G 5*G 20*G
out="$(run create 2>&1)"; rc=$?
chk "25 GiB root, 20 free: reserve 6 and 2 for the install, so 12 GiB (not 14)" \
    "$rc|$(grep -c "^fallocate -l $((12 * G)) $T/root/srv/joinery.img$" "$LOG")" "0|1"
unmount
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
figs root 100*G 20*G 80*G

echo "=== create: a root disk too small, and the disk that would do ==="
# 10 GiB, 4 used, 6 free: the reserve is 6 GiB, so nothing to give.
figs root 10*G 4*G 6*G
out="$(run create 2>&1)"; rc=$?
# Missing: 4 (floor) + 2 (install) + 6 (reserve) - 6 = 6, and a tenth more: 16.6, so 17 GiB.
chk "refused, with the disk that would do (17 GiB) and the spare device, nothing made" \
    "$rc|$(grep -c 'only 0.0 GiB above its reserve and the 2.0 GiB an install still needs; a data root needs at least 4.0 GiB. A root disk of 17.0 GiB or more would do, or a spare device for the data root (--data-root=/dev/sdX)' <<< "$out")|$(grep -c '^fallocate' "$LOG")" "1|1|0"

echo "=== create --server: a bare-metal server's root disk keeps a fixed 3 GiB (install.sh server) ==="
# The same disk: it keeps 3, so 3 to give, and 2 above the 1 GiB the install still needs.
out="$(run create --server 2>&1)"; rc=$?
chk "10 GiB root, 6 free: made, at the 2 GiB the disk can give" \
    "$rc|$(grep -c "^fallocate -l $((2 * G)) $T/root/srv/joinery.img$" "$LOG")" "0|1"
chk "what the root disk keeps is recorded" "$(grep -c "^root_keeps=$((3 * G))$" "$T/root/etc/joinery/data_root")" "1"
# Growth reads the record: 9 GiB free on a 100 GiB disk gives 6, where the share rule (15) would give none.
figs root 100*G 91*G 9*G
figs data 2*G 1*G 1*G
: > "$LOG"
run tick >/dev/null 2>&1
chk "a later growth keeps 3 GiB too, not 15% of the disk" "$(grep -c "^fallocate -l $((8 * G)) " "$LOG")" "1"
unmount
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
# 8 GiB, 5 used, 3 free: it keeps 3, so nothing to give.
figs root 8*G 5*G 3*G
out="$(run create --server 2>&1)"; rc=$?
# Missing: 1 + 1 + 3 - 3 = 2, and a tenth more: 10.2, so 11 GiB.
chk "under 1 GiB to give: refused, naming an 11 GiB disk, nothing made" \
    "$rc|$(grep -c 'needs at least 1.0 GiB. A root disk of 11.0 GiB or more would do' <<< "$out")|$(grep -c '^fallocate' "$LOG")" "1|1|0"
figs root 100*G 20*G 80*G
out="$(run create --server 2>&1)"; rc=$?
chk "100 GiB root, 80 free: the first size as on any host (25 GiB)" \
    "$rc|$(grep -c "^fallocate -l $((25 * G)) $T/root/srv/joinery.img$" "$LOG")" "0|1"
unmount
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
out="$(run create 16G 2>&1)"; rc=$?
chk "a host made without --server records nothing, and keeps the share rule" \
    "$rc|$(grep -c '^root_keeps=' "$T/root/etc/joinery/data_root")" "0|0"
unmount
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
rm -f "$T/fig_data"

echo "=== create all: the whole givable disk, for a multi-tenant host (hosting_launch B4) ==="
out="$(run create all 2>&1)"; rc=$?
chk "100 GiB root, 80 free: reserve 15 and 2 for the install, so 63 GiB" \
    "$rc|$(grep -c "^fallocate -l $((63 * G)) $T/root/srv/joinery.img$" "$LOG")" "0|1"
unmount
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
figs root 25*G 22*G 3*G
out="$(run create all 2>&1)"; rc=$?
chk "create all with too little to give: refused, nothing allocated" \
    "$rc|$(grep -c 'needs at least' <<< "$out")|$(grep -c '^fallocate' "$LOG")" "1|1|0"
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/etc/systemd" "$T/root/run"
: > "$LOG"
figs root 100*G 20*G 80*G

echo "=== units with no data root ==="
out="$(run units 2>&1)"; rc=$?
chk "units with no data root: exit 0, says so, writes nothing" \
    "$rc|$(grep -c 'No data root here' <<< "$out")|$(ls "$T/root/etc/systemd/system" 2>/dev/null | wc -l)" "0|1|0"

echo "=== create: an fstab that cannot be written stays whole, and nothing is made ==="
# The copy stands on /dev/full, where every write finds no room.
stub cp 'if [ -f "$GATE_T/disk_full" ]; then ln -s /dev/full "${@: -1}"; else exec /usr/bin/cp "$@"; fi'
printf 'UUID=abc / ext4 defaults 0 1\n' > "$T/root/etc/fstab"; chmod 640 "$T/root/etc/fstab"; touch "$T/disk_full"
out="$(run create 2>&1)"; rc=$?
chk "refused and said; fstab as it was, no copy, record or image left, nothing mounted" \
    "$rc|$(grep -c 'could not write /etc/fstab' <<< "$out")|$(grep -c 'the data root was not made' <<< "$out")|$(cat "$T/root/etc/fstab")|$(ls "$T/root/etc" | grep -c 'fstab.tmp')|$( [ -e "$T/root/etc/joinery/data_root" ] || [ -e "$T/root/srv/joinery.img" ] && echo left || echo none)|$(grep -c '^mount ' "$LOG")" \
    "1|1|1|UUID=abc / ext4 defaults 0 1|0|none|0"
rm -f "$T/disk_full"; : > "$LOG"

echo "=== create: a file of the first size D7 gives ==="
: > "$T/root/lib/systemd/system/php8.5-fpm.service"
# The root view's stand-in: the folder the mount will hide at /srv/joinery.
mkdir -p "$T/hidden_create/srv/joinery"
imm_stubs
out="$(JOINERY_TEST_ROOT_VIEW="$T/hidden_create" run create 2>&1)"; rc=$?
no_imm_stubs
chk "exit 0" "$rc" "0"
chk "the mount point underneath: root's, mode 000 and immutable, before the first mount (1.24)" \
    "$(stat -c %a "$T/hidden_create/srv/joinery")|$(grep -n -e "^chattr +i $T/hidden_create/srv/joinery$" -e '^mount ' "$LOG" | cut -d: -f2 | cut -d' ' -f1 | paste -sd,)" "0|chattr,mount"
chk "first size: a quarter of the root disk, 25 GiB (above 16)" \
    "$(grep -c "^fallocate -l $((25 * G)) $T/root/srv/joinery.img$" "$LOG")" "1"
chk "formatted XFS with ftype=1 and 4096-byte sectors" "$(grep -c "^mkfs.xfs -q -n ftype=1 -s size=4096 $T/root/srv/joinery.img$" "$LOG")" "1"
chk "recorded: a file, at /srv/joinery.img" \
    "$(grep -c '^backing=file$' "$T/root/etc/joinery/data_root")|$(grep -c '^source=/srv/joinery.img$' "$T/root/etc/joinery/data_root")" "1|1"
chk "fstab: one line, loop, prjquota, nofail" \
    "$(grep -c '^/srv/joinery.img /srv/joinery xfs loop,prjquota,nofail 0 0$' "$T/root/etc/fstab")" "1"
SD="$T/root/etc/systemd/system"
chk "  the lines that were there stay, and the file's mode" \
    "$(head -1 "$T/root/etc/fstab")|$(stat -c %a "$T/root/etc/fstab")" "UUID=abc / ext4 defaults 0 1|640"
chk "the target requires the mount and wants direct I/O" \
    "$(grep -c '^Requires=srv-joinery.mount$' "$SD/joinery-data.target")|$(grep -c '^Wants=joinery-data-dio.service$' "$SD/joinery-data.target")" "1|1"
chk "direct I/O on the loop device, before the target" \
    "$(grep -c 'losetup --direct-io=on' "$SD/joinery-data-dio.service")|$(grep -c '^Before=joinery-data.target$' "$SD/joinery-data-dio.service")" "1|1"
consumers=""
for u in postgresql.service postgresql@.service docker.service containerd.service apache2.service postfix.service postfix@.service rspamd.service php8.5-fpm.service; do
    f="$SD/$u.d/joinery-data-root.conf"
    if [ "$(grep -c '^Requires=joinery-data.target$' "$f" 2>/dev/null)|$(grep -c '^After=joinery-data.target$' "$f" 2>/dev/null)" != "1|1" ]; then consumers="$consumers $u"; fi
done
chk "every consumer, PHP-FPM included, requires the target and starts after it" "${consumers:-all}" "all"
chk "the units are known before the mount, and the target started after it" \
    "$(grep -n -e '^systemctl daemon-reload' -e '^mount ' -e '^systemctl start joinery-data.target' "$LOG" | cut -d: -f2 | cut -d' ' -f1-2 | paste -sd,)" "systemctl daemon-reload,mount $T/root/srv/joinery,systemctl start"
chk "check: 0" "$(run check; echo $?)" "0"
: > "$LOG"
out="$(run create 2>&1)"; rc=$?
chk "create again: nothing more is done" "$rc|$(grep -c 'already mounted' <<< "$out")|$(grep -c -e '^fallocate' -e '^mkfs' -e daemon-reload "$LOG")|$(grep -c joinery.img "$T/root/etc/fstab")" "0|1|0|1"
out="$(run create 40G 2>&1)"
chk "and a size given then is said not to be used (reviewer2 F7)" "$(grep -c 'The size 40G was not used' <<< "$out")" "1"

echo "=== units: a consumer installed after the data root gets its drop-in ==="
# install.sh server makes the data root before PHP, then runs units.
rm -rf "$SD/php8.5-fpm.service.d"
: > "$LOG"
out="$(run units 2>&1)"; rc=$?
f="$SD/php8.5-fpm.service.d/joinery-data-root.conf"
chk "units: exit 0, PHP-FPM requires the target and starts after it, systemd reloaded" \
    "$rc|$(grep -c '^Requires=joinery-data.target$' "$f" 2>/dev/null)|$(grep -c '^After=joinery-data.target$' "$f" 2>/dev/null)|$(grep -c '^systemctl daemon-reload' "$LOG")" "0|1|1|1"
: > "$LOG"
out="$(run units 2>&1)"; rc=$?
chk "units again: nothing written, no reload, nothing mounted" "$rc|$(grep -c -e daemon-reload -e '^mount ' -e '^systemctl start' "$LOG")" "0|0"

echo "=== check, declared and not right ==="
unmount
out="$(run check 2>&1)"; rc=$?
chk "not mounted: exit 1, and says so" "$rc|$(grep -c '/srv/joinery is not mounted' <<< "$out")" "1|1"
touch "$T/mounted"; echo noquota > "$T/opts"
out="$(run check 2>&1)"; rc=$?
chk "mounted without project quotas: exit 1" "$rc|$(grep -c 'without project quotas' <<< "$out")" "1|1"
rm -f "$T/opts"; echo ext4 > "$T/fstype"
out="$(run check 2>&1)"; rc=$?
chk "mounted as another filesystem: exit 1" "$rc|$(grep -c 'mounted as ext4' <<< "$out")" "1|1"
rm -f "$T/fstype"
out="$(run tick 2>&1)"; rc=0; unmount; run tick >/dev/null 2>&1 || rc=$?
chk "tick exits as check: 1 when not mounted" "$rc" "1"
rm -f "$T/root/run/joinery/data-root.not-mounted"; : > "$LOG"
out="$(run tick 2>&1)"; out2="$(run tick 2>&1)"
chk "not mounted, and no run has it: each tick starts it, and says once that it would not mount (B42)" \
    "$(grep -c '^systemctl start joinery-data.target$' "$LOG")|$(grep -c 'did not mount when started' <<< "$out")|$(grep -c 'did not mount' <<< "$out2")" "2|1|0"
cp "$T/bin/systemctl" "$T/systemctl.b42"
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"; [ "$*" = "start joinery-data.target" ] && touch "$GATE_T/mounted"; exit 0'
out="$(run tick 2>&1)"; rc=$?
chk "and when it mounts: exit 0, said, and the once-said note cleared" \
    "$rc|$(grep -c 'mounted it again' <<< "$out")|$( [ -e "$T/root/run/joinery/data-root.not-mounted" ] && echo flag || echo none)" "0|1|none"
chk "and what stopped with it (every consumer requires the target) is started again (B51)" \
    "$(grep -c '^systemctl start --no-block default.target$' "$LOG")" "1"
# A start cut off after cryptsetup opened the volume leaves its mapping over the
# plain image, holding the loop device the mount needs (B49).
cp "$T/bin/cryptsetup" "$T/cryptsetup.b49"
stub cryptsetup 'echo "cryptsetup $*" >> "$GATE_LOG"; [ "$1" = close ] && rm -f "$GATE_T/root/dev/mapper/joinery-data"; exit 0'
unmount; mkdir -p "$T/root/dev/mapper"; : > "$T/root/dev/mapper/joinery-data"; : > "$LOG"
run tick >/dev/null 2>&1
chk "plain, not mounted, the volume's mapping left open: closed, then the data root started (B49)" \
    "$(grep -n -e '^cryptsetup close joinery-data$' -e '^systemctl start joinery-data.target$' "$LOG" | cut -d: -f2 | cut -d' ' -f1-2 | paste -sd,)|$( [ -e "$T/root/dev/mapper/joinery-data" ] && echo open || echo closed)" \
    "cryptsetup close,systemctl start|closed"
cp "$T/cryptsetup.b49" "$T/bin/cryptsetup"
# The root copy a run's unit starts follows the tree once no run needs it (B46).
mkdir -p "$T/root/usr/local/sbin"; echo '# an older release' > "$T/root/usr/local/sbin/joinery-data-root"
run tick >/dev/null 2>&1
chk "the root copy of this tool an older run installed: brought up to this one at the tick (B46)" \
    "$(cmp -s "$T/root/usr/local/sbin/joinery-data-root" "$SCRIPT" && echo same || echo old)" "same"
echo '# an older release' > "$T/root/usr/local/sbin/joinery-data-root"; echo 'reencrypt=encrypt' >> "$T/root/etc/joinery/data_root"
run tick >/dev/null 2>&1
chk "but never while a run is recorded: the run resumes on the copy it started with" \
    "$(cmp -s "$T/root/usr/local/sbin/joinery-data-root" "$SCRIPT" && echo same || echo old)" "old"
sed -i '/^reencrypt=/d' "$T/root/etc/joinery/data_root"; rm -rf "$T/root/usr/local/sbin"; : > "$LOG"

echo "=== stop and start by hand (B17) ==="
cp "$T/bin/systemctl" "$T/systemctl.b17"
# docker.socket starts Docker, a consumer; a PostgreSQL cluster runs, Apache is
# in the middle of a reload, and Postfix failed and waits for systemd's next try ("activating").
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"
case "$*" in
  "list-units --type=socket"*) echo "docker.socket loaded active running Docker Socket" ;;
  "show -p Triggers --value docker.socket") echo docker.service ;;
  "is-active apache2.service") echo reloading; exit 0 ;;
  "is-active postfix.service") echo activating; exit 3 ;;
  "is-active "*) echo inactive; exit 3 ;;
  "list-units --type=service --state=active,activating,reloading,refreshing "*) echo "postgresql@16-main.service loaded active running PostgreSQL" ;;
  "stop srv-joinery.mount") rm -f "$GATE_T/mounted" ;;
  "start joinery-data.target") touch "$GATE_T/mounted" ;;
esac
exit 0'
SF="$T/root/run/joinery/data-root.stopped"
touch "$T/mounted"; rm -f "$SF"; : > "$LOG"
printf 'mail/postfix /var/spool/postfix\n' > "$T/root/etc/joinery/data_binds"
out="$(run stop 2>&1)"; rc=$?
rm -f "$T/root/etc/joinery/data_binds"
chk "stop: the socket that would start a consumer goes first, then the mount" \
    "$rc|$(grep -n -e '^systemctl stop docker.socket$' -e '^systemctl stop srv-joinery.mount$' "$LOG" | cut -d: -f2 | paste -sd,)" \
    "0|systemctl stop docker.socket,systemctl stop srv-joinery.mount"
chk "and what it stopped is recorded, one waiting for its next try too, with when, and said" \
    "$(head -n 1 "$SF" | grep -c '^stopped by hand at ')|$(tail -n +2 "$SF" | paste -sd,)|$(grep -c 'It stays stopped until joinery_data_root.sh start, or the next boot' <<< "$out")" \
    "1|apache2.service,docker.socket,postfix.service,postgresql@16-main.service|1"
chk "the status file the site and the host report read says when, at once (reviewer2 B17 D2)" \
    "$(grep -c '^stopped_by_hand=[0-9]\{4\}-[0-9]\{2\}-[0-9]\{2\} [0-9:]\{8\} UTC$' "$T/root/run/joinery/data-root.status")" "1"
chk "a stop that worked clears its mounts' failed results: a folder mount found busy on the first unmount stays 'failed' otherwise (drs1, 2026-10-17)" \
    "$(grep -c '^systemctl reset-failed srv-joinery.mount var-spool-postfix.mount$' "$LOG")" "1"
: > "$LOG"
out="$(run tick 2>&1)"; rc=$?
chk "the tick leaves a stopped data root stopped: exit 1, nothing started, nothing said" \
    "$rc|$(grep -c '^systemctl start' "$LOG")|${out:-quiet}" "1|0|quiet"
chk "status says it is stopped, and how to start it" \
    "$(run status 2>&1 | grep -c '^state: STOPPED - stopped by hand at .*; joinery_data_root.sh start starts it$')" "1"
out="$(run stop 2>&1)"; rc=$?
chk "stop again: nothing to stop, and since when" "$rc|$(grep -c 'not running; nothing to stop (stopped by hand at' <<< "$out")" "0|1"
: > "$LOG"
out="$(run start 2>&1)"; rc=$?
chk "start: the data root, then what the stop stopped, then the record gone" \
    "$rc|$(grep -e '^systemctl start joinery-data.target$' -e '^systemctl start apache2.service docker.socket postfix.service postgresql@16-main.service$' "$LOG" | paste -sd,)|$( [ -e "$SF" ] && echo kept || echo gone)|$(grep -c '^data root: started, with apache2.service docker.socket postfix.service postgresql@16-main.service$' <<< "$out")" \
    "0|systemctl start joinery-data.target,systemctl start apache2.service docker.socket postfix.service postgresql@16-main.service|gone|1"
chk "and the status file says it is not stopped" "$(grep -c '^stopped_by_hand=$' "$T/root/run/joinery/data-root.status")" "1"
# Something keeps the filesystem mounted elsewhere, and no service owns it.
mkdir -p "$T/root/proc/self"
printf '36 25 0:42 / /srv/joinery rw - xfs /dev/loop7 rw\n37 25 0:42 /x /var/spool/postfix/dev/log rw - xfs /dev/loop7 rw\n' > "$T/root/proc/self/mountinfo"
stub fuser 'exit 1'
: > "$LOG"
out="$(run stop 2>&1)"; rc=$?
chk "a filesystem something will not let go of: exit 1, said, started again, no record left" \
    "$rc|$(grep -c 'still mounted at /srv/joinery /var/spool/postfix/dev/log' <<< "$out")|$(grep -c -e '^systemctl start joinery-data.target$' -e '^systemctl start --no-block apache2.service docker.socket postfix.service postgresql@16-main.service$' "$LOG")|$( [ -e "$SF" ] && echo kept || echo gone)" \
    "1|1|2|gone"
rm -rf "$T/root/proc" "$T/bin/fuser"
echo 'reencrypt=encrypt' >> "$T/root/etc/joinery/data_root"; touch "$T/mounted"; : > "$LOG"
out="$(run stop 2>&1)"; rc=$?
chk "stop while a run is recorded: refused, nothing stopped" "$rc|$(grep -c 'is running' <<< "$out")|$(grep -c '^systemctl stop' "$LOG")" "1|1|0"
sed -i '/^reencrypt=/d' "$T/root/etc/joinery/data_root"
# Started some other way (systemctl, or a repair restarting a service that
# requires it): the next tick drops the stop's record and starts what the
# stop stopped, as start does (drs1, 2026-10-17: they stayed down).
printf 'stopped by hand at then\napache2.service\npostfix.service\n' > "$SF"; touch "$T/mounted"; : > "$LOG"
figs data 20*G 4*G 16*G
run tick >/dev/null 2>&1
chk "a running data root's stale stop record is dropped by the tick" "$( [ -e "$SF" ] && echo kept || echo gone)" "gone"
chk "and what the stop stopped is started again" "$(grep -c '^systemctl start --no-block apache2.service postfix.service$' "$LOG")" "1"
cp "$T/systemctl.b17" "$T/bin/systemctl"; : > "$LOG"
unmount; : > "$LOG"
( exec 8>>"$T/root/run/joinery/data-root.lock"; flock 8; run tick >/dev/null 2>&1 )
chk "while a run holds the data root's lock (an encrypt's start): left stopped" "$(grep -c '^systemctl start joinery-data.target$' "$LOG")" "0"
cp "$T/systemctl.b42" "$T/bin/systemctl"
touch "$T/mounted"
mkdir -p "$T/root/run/joinery/data-root-key.Ab12Cd" "$T/root/etc/joinery/data-root"; : > "$T/root/srv/joinery.img.recovery"; : > "$T/root/etc/joinery/data-root/driving-slot.recovery"
out="$(run tick 2>&1)"; out2="$(run tick 2>&1)"
chk "plain and mounted: the keys and sealed copies a cut-off start left go, said once (B42)" \
    "$(ls -d "$T"/root/run/joinery/data-root-key.* "$T/root/srv/joinery.img.recovery" "$T/root/etc/joinery/data-root/driving-slot.recovery" 2>/dev/null | wc -l)|$(grep -c 'start left behind' <<< "$out")|$(grep -c 'start left behind' <<< "$out2")" "0|1|0"

echo "=== tick: the units ==="
: > "$LOG"
out="$(run tick 2>&1)"; rc=$?
figs data 25*G 2*G 23*G
out="$(run tick 2>&1)"; rc=$?
chk "with the units right and room to spare: exit 0, silent, no reload, no growth" \
    "$rc|${#out}|$(grep -c -e daemon-reload -e '^fallocate' "$LOG")" "0|0|0"
rm -f "$SD/docker.service.d/joinery-data-root.conf"
: > "$T/root/lib/systemd/system/php8.6-fpm.service"
out="$(run tick 2>&1)"
chk "a drop-in removed, and a PHP-FPM installed later: both written, one reload" \
    "$( [ -f "$SD/docker.service.d/joinery-data-root.conf" ] && echo y)|$( [ -f "$SD/php8.6-fpm.service.d/joinery-data-root.conf" ] && echo y)|$(grep -c daemon-reload "$LOG")" "y|y|1"

echo "=== tick: the data root's own mount point, underneath it (1.24) ==="
# A data root made before 1.24: the folder its mount hides is a plain one.
imm_stubs
HV="$T/hidden_tick"; mkdir -p "$HV/srv/joinery"
unlock_hv() { chmod 755 "$HV/srv/joinery"; rm -f "$T/immutable"; }
seen="$T/root/run/joinery/data-root.mountpoint-seen"; rm -f "$seen"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"; rc=$?
chk "an empty one: locked at the boot's first tick, quietly, and recorded so; the data root itself is not touched" \
    "$rc|${#out}|$(stat -c %a "$HV/srv/joinery")|$(grep -cxF "$HV/srv/joinery" "$T/immutable")|$(stat -c %a "$T/root/srv/joinery")|$(cat "$seen")|$(stat -c %a "$seen")" "0|0|0|1|755|locked|644"
unlock_hv; : > "$HV/srv/joinery/storage.db"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "looked at once a boot: the next tick does not look again" "$(stat -c %a "$HV/srv/joinery")|${#out}" "755|0"
rm -f "$seen"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"; rc=$?
out2="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "one holding files: named once, left as it is, and the tick goes on" \
    "$rc|$(grep -c "/srv/joinery underneath the data root holds files" <<< "$out")|$(grep -c 'holds files' <<< "$out2")|$(stat -c %a "$HV/srv/joinery")|$(ls "$HV/srv/joinery")" \
    "0|1|0|755|storage.db"
chk "and recorded so" "$(cat "$seen")" "holds-files"
rm -f "$HV/srv/joinery/storage.db"; : > "$seen"
JOINERY_TEST_ROOT_VIEW="$HV" run tick >/dev/null 2>&1
chk "a flag that records nothing: looked at again" "$(stat -c %a "$HV/srv/joinery")|$(cat "$seen")" "0|locked"
rm -f "$seen"; : > "$LOG"
JOINERY_TEST_ROOT_VIEW="$HV" run tick >/dev/null 2>&1
chk "already immutable at the next boot: recorded locked, and not locked again" "$(cat "$seen")|$(grep -c '^chattr' "$LOG")" "locked|0"
unlock_hv
# A root disk whose filesystem will not take the immutable flag: mode 000
# alone, which root (and so podman) passes straight through.
stub chattr 'echo "chattr $*" >> "$GATE_LOG"; exit 0'
rm -f "$seen"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"; rc=$?
out2="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "a filesystem without the immutable flag: mode 000, recorded mode-only, not locked, said once (reviewer2)" \
    "$rc|$(stat -c %a "$HV/srv/joinery")|$(cat "$seen")|$(grep -c 'would not take the immutable flag' <<< "$out")|$(grep -c 'immutable' <<< "$out2")" "0|0|mode-only|1|0"
# A look that could not lock it is tried again each tick, quietly, until the
# folder stands differently (1.38; found by reviewer2, 2026-12-15).
unlock_hv; imm_stubs; rm -f "$seen"
stub chmod '[ "$1" = "000" ] && [ -e "$GATE_T/chmod_fails" ] && exit 1; exec /usr/bin/chmod "$@"'
: > "$T/chmod_fails"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
out2="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "a folder that could not be locked: recorded failed and said once; the next tick tries again and says nothing" \
    "$(cat "$seen")|$(grep -c 'could not be locked' <<< "$out")|${#out2}|$(stat -c %a "$HV/srv/joinery")" "failed|1|0|755"
rm -f "$T/chmod_fails"
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
out2="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "once it can be locked: locked at that tick, the record follows, said once, and it is not looked at again" \
    "$(cat "$seen")|$(stat -c %a "$HV/srv/joinery")|$(grep -c 'is locked now' <<< "$out")|${#out2}|$(ls "$T/root/run/joinery" | grep -c 'data-root.look')" "locked|0|1|0|0"
unlock_hv; : > "$T/chmod_fails"; printf 'failed\n' > "$seen"; : > "$HV/srv/joinery/storage.db"
: > "$T/root/run/joinery/data-root.look.Stale1"   # as a tick killed mid-look leaves
out="$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1)"
chk "a failed look that now finds files: recorded holds-files and named, once; a look file a killed tick left is cleared" \
    "$(cat "$seen")|$(grep -c 'holds files' <<< "$out")|$(JOINERY_TEST_ROOT_VIEW="$HV" run tick 2>&1 | wc -c)|$(ls "$T/root/run/joinery" | grep -c 'data-root.look')" "holds-files|1|0|0"
rm -f "$HV/srv/joinery/storage.db" "$T/chmod_fails" "$T/bin/chmod"
unlock_hv; no_imm_stubs
rm -f "$seen"
out="$(run tick 2>&1)"
out2="$(run tick 2>&1)"
chk "an unreachable look is tried again too, and stays quiet while nothing changes" "$(cat "$seen")|${#out2}" "unreachable|0"
rm -f "$seen"
out="$(run tick 2>&1)"
chk "a test root that gives no view: the data root's own folder is never locked, and nothing is said to be" \
    "$(stat -c %a "$T/root/srv/joinery")|${#out}|$(cat "$seen")" "755|0|unreachable"

echo "=== tick: growth (D7) ==="
: > "$LOG"
# 25 GiB with 9 GiB free: above the 8 GiB line, so it waits.
figs data 25*G 16*G 9*G
run tick >/dev/null 2>&1
chk "9 GiB of 25 free: no growth" "$(grep -c '^fallocate' "$LOG")" "0"
# 5 GiB free: under it. The largest of 25*1.25, 20+12, 20/0.7, rounded up: 32 GiB.
figs data 25*G 20*G 5*G
out="$(run tick 2>&1)"
chk "5 GiB of 25 free: grows to 32 GiB" "$(grep -c "^fallocate -l $((32 * G)) $T/root/srv/joinery.img$" "$LOG")" "1"
chk "the loop device rereads its file, then the filesystem grows" \
    "$(grep -n -e '^losetup -c /dev/loop7' -e "^xfs_growfs $T/root/srv/joinery$" "$LOG" | cut -d: -f2 | cut -c1-8 | paste -sd,)" "losetup ,xfs_grow"
chk "and the transcript says so" "$out" "data root: grew from 25.0 GiB to 32.0 GiB"
: > "$LOG"
# The root disk now has 18 GiB free: 3 above its 15 GiB reserve.
figs root 100*G 82*G 18*G
figs data 32*G 28*G 4*G
out="$(run tick 2>&1)"
chk "the root disk can give 3 GiB: grows by 3, to 35 GiB, not to D7's 40" \
    "$(grep -c "^fallocate -l $((35 * G)) " "$LOG")|$out" "1|data root: grew from 32.0 GiB to 35.0 GiB"
: > "$LOG"
figs root 100*G 84*G 15*G+512*1024*1024
figs data 35*G 33*G 2*G
out="$(run tick 2>&1)"
chk "under 1 GiB to give: no growth, and it says why" \
    "$(grep -c '^fallocate' "$LOG")|$(grep -c 'cannot grow: 2.0 GiB free of 35.0 GiB, and the root disk has 0.5 GiB to give above its reserve' <<< "$out")" "0|1"
out="$(run tick 2>&1)"
chk "said once: the next tick is silent" "${#out}" "0"
chk "status says it too" "$(run status 2>&1 | grep -c 'the root disk can give 0.5 GiB more')" "1"
figs root 100*G 60*G 40*G
run tick >/dev/null 2>&1
chk "once it can grow again, it does, and the note is cleared" \
    "$(grep -c '^fallocate' "$LOG")|$( [ -e "$T/root/run/joinery/data-root.cannot-grow" ] && echo kept || echo cleared)" "1|cleared"

echo "=== a growth cut short between the file and its filesystem is finished by the next one ==="
# Killed after fallocate: the file is 40 GiB, the filesystem still 35, and the root disk has nothing more to give.
figs root 100*G 84*G 15*G+512*1024*1024
figs data 35*G 33*G 2*G
truncate -s $(( 40 * G )) "$T/root/srv/joinery.img"
stub xfs_info 'echo "data     =                       bsize=4096   blocks=$(cat "$GATE_T/xfs_blocks"), imaxpct=25"'
echo $(( 35 * G / 4096 )) > "$T/xfs_blocks"
for how in tick "grow nowait"; do
    : > "$LOG"; out="$(run $how 2>&1)"; rc=$?
    chk "$how: the loop device rereads the file, the filesystem follows, and what it says is the filesystem's size" \
        "$rc|$(grep -e '^losetup -c' -e '^xfs_growfs' "$LOG" | cut -d' ' -f1 | paste -sd,)|$out" "0|losetup,xfs_growfs|data root: grew from 35.0 GiB to 40.0 GiB"
done
echo $(( 40 * G / 4096 )) > "$T/xfs_blocks"; : > "$LOG"
out="$(run grow 2>&1)"
chk "the filesystem fills its file: not again, and it cannot grow" "$(grep -c '^xfs_growfs' "$LOG")|$(grep -c 'cannot grow: 2.0 GiB free' <<< "$out")" "0|1"
# With room left it is finished all the same, and a hand that asks for the size the file has gets it.
echo $(( 35 * G / 4096 )) > "$T/xfs_blocks"; figs data 35*G 10*G 25*G
for how in tick grow "grow 40G" "grow 37G"; do
    : > "$LOG"; out="$(run $how 2>&1)"; rc=$?
    chk "$how with room left: finished too" \
        "$rc|$(grep -c "^fallocate -l $((40 * G)) " "$LOG")|$(grep -c '^xfs_growfs' "$LOG")|$out" "0|1|1|data root: grew from 35.0 GiB to 40.0 GiB"
done
: > "$LOG"; out="$(run grow 35G 2>&1)"; rc=$?
chk "grow to the size the filesystem has: refused" "$rc|$(grep -c 'is 35.0 GiB already' <<< "$out")|$(grep -c '^fallocate' "$LOG")" "1|1|0"
# An encrypted volume's file is larger than its filesystem by its 32 MiB header, always: no growth was cut short.
truncate -s $(( 35 * G + 32 * 1024 * 1024 )) "$T/root/srv/joinery.img"
: > "$LOG"; out="$(run tick 2>&1)"
chk "a file larger by a header, with room left: nothing to do" "$(grep -c -e '^fallocate' -e '^xfs_growfs' "$LOG")|$out" "0|"
figs root 100*G 20*G 80*G; figs data 35*G 33*G 2*G
: > "$LOG"; out="$(run tick 2>&1)"
chk "and filling: an ordinary growth, to 48 GiB" "$(grep -c "^fallocate -l $((48 * G)) " "$LOG")|$out" "1|data root: grew from 35.0 GiB to 48.0 GiB"
truncate -s $(( 40 * G )) "$T/root/srv/joinery.img"
stub xfs_info 'exit 1'

echo "=== grow nowait, a restore's: another run at work is no reason to wait ==="
figs root 100*G 20*G 80*G
( exec 8>>"$T/root/run/joinery/data-root.lock"; flock 8; : > "$LOG"; SECONDS=0
  out="$(run grow nowait 2>&1 8>&-)"; rc=$?
  echo "$rc|$(grep -c 'another run is at work on it; nothing to grow now' <<< "$out")|$(grep -c '^fallocate' "$LOG")|$(( SECONDS < 5 ))" > "$T/nowait" )
chk "exit 0, says so, grows nothing, at once" "$(cat "$T/nowait")" "0|1|0|1"

echo "=== tick: upkeep that fails on a mounted data root is said, and is not 'not ready' (reviewer2 F1) ==="
figs root 100*G 20*G 80*G
figs data 40*G 36*G 4*G
cp "$T/bin/fallocate" "$T/fallocate.ok"
stub fallocate 'echo "fallocate $*" >> "$GATE_LOG"; exit 1'
out="$(run tick 2>&1)"; rc=$?
chk "a growth that fails: exit 0, and the transcript says so" \
    "$rc|$(grep -c 'upkeep did not finish' <<< "$out")|$(grep -c 'could not extend' <<< "$out")" "0|1|1"
cp "$T/fallocate.ok" "$T/bin/fallocate"
figs data 40*G 2*G 38*G
cp "$T/bin/systemctl" "$T/systemctl.ok"
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"; [ "$1" = daemon-reload ] && exit 1; exit 0'
rm -f "$SD/apache2.service.d/joinery-data-root.conf"
out="$(run tick 2>&1)"; rc=$?
chk "a reload systemd refuses: exit 0, said, and check still 0" \
    "$rc|$(grep -c 'daemon-reload failed' <<< "$out")|$(grep -c 'upkeep did not finish' <<< "$out")|$(run check >/dev/null 2>&1; echo $?)" "0|1|1|0"
cp "$T/systemctl.ok" "$T/bin/systemctl"
run tick >/dev/null 2>&1

echo "=== the image stays whole: no discard reaches it, and space one took back is allocated again ==="
: > "$LOG"
mkdir -p "$T/root/sys/block/loop7/queue"
echo 4294966784 > "$T/root/sys/block/loop7/queue/discard_max_bytes"
touch "$T/holes"
out="$(run tick 2>&1)"; rc=$?
chk "the loop device stops passing discards to the file, and says so" \
    "$rc|$(cat "$T/root/sys/block/loop7/queue/discard_max_bytes")|$(grep -c 'passes no discard' <<< "$out")" "0|0|1"
cur="$(stat -c %s "$T/root/srv/joinery.img")"
chk "holes a discard punched are allocated again, at the image's own size, and said" \
    "$(grep -c "^fallocate -l ${cur} $T/root/srv/joinery.img$" "$LOG")|$(grep -c 'allocated again' <<< "$out")" "1|1"
rm -f "$T/holes"; : > "$LOG"
out="$(run tick 2>&1)"
chk "whole and passing no discard: the next tick does neither" "$(grep -c '^fallocate' "$LOG")|${#out}" "0|0"
chk "the direct I/O unit turns discards off at every boot" \
    "$(grep -c 'queue/discard_max_bytes' "$SD/joinery-data-dio.service")" "1"
rm -r "${T:?}/root/sys"

echo "=== grow SIZE ==="
: > "$LOG"
cur="$(stat -c %s "$T/root/srv/joinery.img")"
out="$(run grow 20G 2>&1)"; rc=$?
chk "never shrinks" "$rc|$(grep -c 'never shrinks' <<< "$out")" "1|1"
figs root 100*G 70*G 30*G
out="$(run grow $(( cur / G + 16 ))G 2>&1)"; rc=$?
chk "never takes the root disk under its reserve (15 to give)" "$rc|$(grep -c 'under its reserve' <<< "$out")" "1|1"
out="$(run grow $(( cur / G + 15 ))G 2>&1)"; rc=$?
chk "grows to a size it can give" "$rc|$(grep -c "^fallocate -l $(( (cur / G + 15) * G )) " "$LOG")" "0|1"

echo "=== bind and unbind (WP2, D1) ==="
figs root 100*G 20*G 80*G
figs data 40*G 2*G 38*G
# A mount unit's start puts its place where its path is (a symlink stands in
# for the bind: stat follows it, as it would see the mounted directory); its
# stop takes it away. GATE_BIND_FAIL makes every start fail.
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"
case "$1 $2" in
  "start "*.mount|"stop "*.mount)
    # systemd knows a started mount from mountinfo even once its file is gone.
    mkdir -p "$GATE_T/active"
    if [ "$1" = start ]; then
      f="$GATE_T/root/etc/systemd/system/$2"; [ -f "$f" ] || exit 5
      what="$(sed -n "s/^What=//p" "$f")"; where="$(sed -n "s/^Where=//p" "$f")"
      [ -f "$GATE_T/bind_fail" ] && exit 1
      rmdir "$GATE_T/root$where" 2>/dev/null; ln -sfn "$GATE_T/root$what" "$GATE_T/root$where"
      echo "$where" > "$GATE_T/active/$2"
    else
      [ -f "$GATE_T/active/$2" ] || exit 5
      # stop_fail names units that will not stop (a busy mount); othermounts
      # loses the line of a mount that stopped.
      grep -qxF "$2" "$GATE_T/stop_fail" 2>/dev/null && exit 1
      where="$(cat "$GATE_T/active/$2")"; rm -f "$GATE_T/active/$2"
      [ -f "$GATE_T/othermounts" ] && sed -i "\|^$GATE_T/root$where |d" "$GATE_T/othermounts"
      rm -f "$GATE_T/root$where"; mkdir -p "$GATE_T/root$where"; chmod 000 "$GATE_T/root$where"
    fi ;;
esac
exit 0'
run tick >/dev/null 2>&1
chk "a plain data root: none of D10 (no core dump, /tmp, journal or rsyslog settings)" \
    "$(ls "$T/root/etc/sysctl.d/60-joinery-data-root.conf" "$SD/tmp.mount" "$T/root/etc/systemd/journald.conf.d/joinery-data-root.conf" "$SD/rsyslog.service.d/joinery-data-root.conf" 2>/dev/null | wc -l)" "0"
: > "$LOG"
B="$T/root/etc/joinery/data_binds"
out="$(run bind ../etc /var/lib/x 2>&1)"; rc=$?
chk "a place with .. in it is refused" "$rc|$(grep -c "'../etc' is not a path" <<< "$out")" "1|1"
out="$(run bind postgresql var/lib/postgresql 2>&1)"; rc=$?
chk "a relative path is refused" "$rc|$(grep -c 'is not an absolute path' <<< "$out")" "1|1"
out="$(run bind postgresql /srv/joinery/x 2>&1)"; rc=$?
chk "a path inside the data root is refused" "$rc|$(grep -c 'is not an absolute path outside the data root' <<< "$out")" "1|1"
out="$(run bind postgresql /var/lib/../etc 2>&1)"; rc=$?
chk "a path with .. in it is refused" "$rc" "1"
unmount
out="$(run bind postgresql /var/lib/postgresql 2>&1)"; rc=$?
chk "refused while the data root is not mounted" "$rc|$(grep -c 'the data root is not mounted' <<< "$out")" "1|1"
touch "$T/mounted"
chk "and nothing was recorded or written" "$( [ -e "$B" ] && echo rec || echo none)|$(grep -c -e '^systemctl start' -e daemon-reload "$LOG")" "none|0"

mkdir -p "$T/root/var/lib/postgresql"; chmod 750 "$T/root/var/lib/postgresql"
out="$(run bind postgresql /var/lib/postgresql 2>&1)"; rc=$?
chk "bind an empty path: exit 0, and says where it is" "$rc|$(tail -n 1 <<< "$out")" "0|/var/lib/postgresql is on the data root (/srv/joinery/postgresql)"
chk "recorded once" "$(grep -c '^postgresql /var/lib/postgresql$' "$B")" "1"
chk "the new place took the path's mode" "$(stat -c %a "$T/root/srv/joinery/postgresql")" "750"
U="$SD/var-lib-postgresql.mount"
chk "its unit: the place onto the path, a bind, after the data root's mount" \
    "$(grep -c '^What=/srv/joinery/postgresql$' "$U")|$(grep -c '^Where=/var/lib/postgresql$' "$U")|$(grep -c '^Options=bind$' "$U")|$(grep -c '^Requires=srv-joinery.mount$' "$U")" "1|1|1|1"
chk "the target requires it and orders after it" \
    "$(grep -c '^Requires=var-lib-postgresql.mount$' "$SD/joinery-data.target")|$(grep -c '^After=var-lib-postgresql.mount$' "$SD/joinery-data.target")" "1|1"
chk "units reloaded before it is started" \
    "$(grep -e '^systemctl daemon-reload' -e '^systemctl start var-lib' "$LOG" | cut -d' ' -f2 | paste -sd,)" "daemon-reload,start"
chk "check: 0, and status lists it" "$(run check >/dev/null 2>&1; echo $?)|$(run status 2>&1 | grep -c '^mount: /var/lib/postgresql <- postgresql$')" "0|1"
: > "$LOG"
out="$(run bind postgresql /var/lib/postgresql 2>&1)"; rc=$?
chk "bind again: exit 0, still one line, nothing restarted" "$rc|$(grep -c postgresql "$B")|$(grep -c -e '^systemctl start' -e daemon-reload "$LOG")" "0|1|0"

out="$(run bind postgresql /var/lib/other 2>&1)"; rc=$?
chk "one place mounts at one path" "$rc|$(grep -c 'is already mounted at /var/lib/postgresql' <<< "$out")" "1|1"
out="$(run bind pg2 /var/lib/postgresql 2>&1)"; rc=$?
chk "one path mounts one place" "$rc|$(grep -c 'is already mounted from /srv/joinery/postgresql' <<< "$out")" "1|1"

mkdir -p "$T/root/var/www/html/s1/uploads"; echo photo > "$T/root/var/www/html/s1/uploads/a.jpg"
: > "$LOG"
out="$(run bind sites/s1/uploads /var/www/html/s1/uploads 2>&1)"; rc=$?
chk "a path holding data: exit 3, it says so, nothing changed" \
    "$rc|$(grep -c 'holds data' <<< "$out")|$(grep -c s1 "$B")|$(cat "$T/root/var/www/html/s1/uploads/a.jpg")|$( [ -e "$T/root/srv/joinery/sites/s1" ] && echo made || echo none)|$(wc -l < "$LOG" | tr -d ' ')" "3|1|0|photo|none|0"
echo "$T/root/var/www/html/s2/uploads" > "$T/othermounts"
mkdir -p "$T/root/var/www/html/s2/uploads"
out="$(run bind sites/s2/uploads /var/www/html/s2/uploads 2>&1)"; rc=$?
chk "a path something else is mounted at is refused" "$rc|$(grep -c 'something else is mounted' <<< "$out")" "1|1"
rm -f "$T/othermounts"

touch "$T/bind_fail"
out="$(run bind sites/s3/logs /var/www/html/s3/logs 2>&1)"; rc=$?
chk "a mount that does not take: exit 1, and the unit to look at" "$rc|$(grep -c 'see: systemctl status var-www-html-s3-logs.mount' <<< "$out")" "1|1"
chk "the path underneath is locked: mode 000" "$(stat -c %a "$T/root/var/www/html/s3/logs")" "0"
out="$(run check 2>&1)"; rc=$?
chk "check: 1, naming the path that is not mounted" "$rc|$(grep -c '/var/www/html/s3/logs is not mounted from /srv/joinery/sites/s3/logs' <<< "$out")" "1|1"
out="$(run tick 2>&1)"; rc=$?
chk "tick, while it still will not mount: 1, not ready" "$rc" "1"
rm -f "$T/bind_fail"
out="$(run tick 2>&1)"; rc=$?
chk "tick, once it will: mounts it, says so, exit 0" "$rc|$out" "0|data root: mounted /var/www/html/s3/logs again"

echo keep > "$T/root/srv/joinery/sites/s3/logs/error.log"
: > "$LOG"
echo "# Written by someone else" > "$SD/mnt-other.mount"
out="$(run unbind /var/www/html/s3/logs 2>&1)"; rc=$?
chk "unbind: exit 0, unmounted, no longer recorded, and says where the data is" \
    "$rc|$(grep -c '^systemctl stop var-www-html-s3-logs.mount$' "$LOG")|$(grep -c s3 "$B")|$(grep -c 'its data stays at /srv/joinery/sites/s3/logs' <<< "$out")" "0|1|0|1"
chk "its unit is gone, and the target no longer requires it" \
    "$( [ -e "$SD/var-www-html-s3-logs.mount" ] && echo kept || echo gone)|$(grep -c s3 "$SD/joinery-data.target")" "gone|0"
chk "the target let it go before it was unmounted, so no consumer stopped with it (reviewer2 F1)" \
    "$(grep -e '^systemctl daemon-reload' -e '^systemctl stop var-www-html-s3-logs.mount' "$LOG" | cut -d' ' -f2 | paste -sd,)" "daemon-reload,stop"
chk "the path is left an empty folder with its place's mode, not locked (reviewer2 F4)" \
    "$(stat -c %a "$T/root/var/www/html/s3/logs")|$(stat -c %a "$T/root/srv/joinery/sites/s3/logs")" "$(stat -c %a "$T/root/srv/joinery/sites/s3/logs")|$(stat -c %a "$T/root/srv/joinery/sites/s3/logs")"
chk "the data stays; a mount unit this script did not write stays" \
    "$(cat "$T/root/srv/joinery/sites/s3/logs/error.log")|$( [ -e "$SD/mnt-other.mount" ] && echo kept)" "keep|kept"
out="$(run unbind /var/www/html/s3/logs 2>&1)"; rc=$?
chk "unbind what is not mounted from it: refused" "$rc|$(grep -c 'is not mounted from the data root' <<< "$out")" "1|1"
chk "check: 0 again" "$(run check >/dev/null 2>&1; echo $?)" "0"

echo "=== remove-site: a removed site's mounts and data go (reviewer2 F2) ==="
for d in uploads logs; do run bind "sites/s4/$d" "/var/www/html/s4/$d" >/dev/null 2>&1; done
run bind sites/s4x/uploads /var/www/html/s4x/uploads >/dev/null 2>&1
echo photo > "$T/root/srv/joinery/sites/s4/uploads/a.jpg"
unmount
out="$(run remove-site s4 2>&1)"; rc=$?
chk "refused while the data root is down, nothing changed" "$rc|$(grep -c 'which is not mounted' <<< "$out")|$(grep -c '^sites/s4/' "$B")" "1|1|2"
touch "$T/mounted"; : > "$LOG"
out="$(run remove-site s4 2>&1)"; rc=$?
chk "exit 0, both mounts taken away and its data removed" \
    "$rc|$(grep -c '^sites/s4/' "$B")|$( [ -e "$T/root/srv/joinery/sites/s4" ] && echo kept || echo gone)|$(grep -c '2 mount(s) taken away and its data on the data root removed' <<< "$out")" "0|0|gone|1"
chk "a site whose name starts with it keeps its own" "$(grep -c '^sites/s4x/uploads ' "$B")|$( [ -d "$T/root/srv/joinery/sites/s4x/uploads" ] && echo kept)" "1|kept"
chk "check: 0, so nothing on the host waits on the removed site" "$(run check >/dev/null 2>&1; echo $?)" "0"
chk "a site with nothing on the data root: exit 0, silent" "$(run remove-site nosuch 2>&1; echo $?)" "0"
chk "a name that is not a site name is refused" "$(run remove-site ../etc >/dev/null 2>&1; echo $?)" "1"

echo "=== remove-site: a mount that will not unmount keeps its record; a mount left by an earlier run goes (1.34) ==="
# A removal raced the web server's reload: the logs mount was busy, its record
# was already gone, and the run after it removed the data under the live mount.
for d in logs cache; do run bind "sites/s5/$d" "/var/www/html/s5/$d" >/dev/null 2>&1; done
echo keep > "$T/root/srv/joinery/sites/s5/logs/error.log"
echo var-www-html-s5-logs.mount > "$T/stop_fail"; : > "$LOG"
out="$(run remove-site s5 2>&1)"; rc=$?
chk "a mount that is busy: exit 1, said, and the site's data stays" \
    "$rc|$(grep -c 'is still mounted and its record is kept' <<< "$out")|$(cat "$T/root/srv/joinery/sites/s5/logs/error.log")" "1|1|keep"
chk "its record is back, with the record not yet released, and their units with them" \
    "$(grep -c '^sites/s5/' "$B")|$( [ -e "$SD/var-www-html-s5-logs.mount" ] && echo unit)|$( [ -e "$SD/var-www-html-s5-cache.mount" ] && echo unit)" "2|unit|unit"
chk "it was tried five times before it was given up" "$(grep -c '^systemctl stop var-www-html-s5-logs.mount$' "$LOG")" "5"
rm -f "$T/stop_fail"; : > "$LOG"
out="$(run remove-site s5 2>&1)"; rc=$?
chk "run again once it is free: exit 0, both taken away, its data removed" \
    "$rc|$(grep -c '^sites/s5/' "$B")|$( [ -e "$T/root/srv/joinery/sites/s5" ] && echo kept || echo gone)|$(grep -c '2 mount(s) taken away and its data on the data root removed' <<< "$out")" "0|0|gone|1"
run bind sites/s6/logs /var/www/html/s6/logs >/dev/null 2>&1
echo keep > "$T/root/srv/joinery/sites/s6/logs/error.log"
sed -i '/^sites\/s6\/logs /d' "$B"
printf '%s %s\n' "$T/root/var/www/html/s6/logs" "/dev/loop0[/sites/s6/logs]" > "$T/othermounts"
: > "$LOG"
out="$(run remove-site s6 2>&1)"; rc=$?
rm -f "$T/othermounts"
chk "a mount of the site's data that no record names is taken away with the site, and its data goes" \
    "$rc|$(grep -c '^systemctl stop var-www-html-s6-logs.mount$' "$LOG")|$( [ -e "$T/root/srv/joinery/sites/s6" ] && echo kept || echo gone)|$(grep -c '1 mount(s) taken away and its data on the data root removed' <<< "$out")" "0|1|gone|1"

echo "=== remove-site: a mount found at the last look keeps the data, however long the mount table is (1.45) ==="
run bind sites/s7/logs /var/www/html/s7/logs >/dev/null 2>&1
echo keep > "$T/root/srv/joinery/sites/s7/logs/error.log"
cp "$T/bin/findmnt" "$T/findmnt.ok"
{ sed '$d' "$T/findmnt.ok" | sed 's|^case "\$\*" in$|&\n  "-rn -o SOURCE") echo "/dev/loop0[/sites/s7/logs]"; for i in {1..4000}; do echo "/dev/loop0[/sites/other$i/uploads]"; done ;;|'; echo esac; } > "$T/bin/findmnt"
cp "$T/bin/findmnt" "$T/bin/findmnt.long"
out="$(run remove-site s7 2>&1)"; rc=$?
cp "$T/findmnt.ok" "$T/bin/findmnt"
chk "exit 1, said, and the data stays" \
    "$rc|$(grep -c "a mount of s7's data is still in place" <<< "$out")|$(cat "$T/root/srv/joinery/sites/s7/logs/error.log" 2>/dev/null)" "1|1|keep"
# A full disk, as far as a program sees it: nothing over 64 KB can be written.
cp "$T/bin/findmnt.long" "$T/bin/findmnt"
out="$( (trap '' XFSZ; ulimit -f 64; run remove-site s7) 2>&1)"; rc=$?
cp "$T/findmnt.ok" "$T/bin/findmnt"; rm -f "$T/bin/findmnt.long"
chk "and so on a full disk, where no long answer can be put in a file" \
    "$rc|$(grep -c "a mount of s7's data is still in place" <<< "$out")|$(cat "$T/root/srv/joinery/sites/s7/logs/error.log" 2>/dev/null)" "1|1|keep"

{ sed '$d' "$T/findmnt.ok" | sed 's|^case "\$\*" in$|&\n  "-rn -o SOURCE") exit 1 ;;|'; echo esac; } > "$T/bin/findmnt"
out="$(run remove-site s7 2>&1)"; rc=$?
cp "$T/findmnt.ok" "$T/bin/findmnt"
chk "mounts that cannot be read keep the data too" \
    "$rc|$(grep -c "mounts could not be read (findmnt), so s7's data is kept" <<< "$out")|$(cat "$T/root/srv/joinery/sites/s7/logs/error.log" 2>/dev/null)" "1|1|keep"
out="$(run remove-site s7 2>&1)"; rc=$?
chk "and read again with nothing mounted, it goes" "$rc|$([ -e "$T/root/srv/joinery/sites/s7" ] && echo there || echo gone)" "0|gone"

echo "=== migrate (WP3, D5): an install's data moves onto the data root ==="
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/srv/joinery" "$T/root/srv/joinery.old" "$SD" "$T/root/run" "$T/root/var" "$T/active"
unmount; : > "$LOG"
figs root 100*G 20*G 80*G
figs data 25*G 1*G 24*G
moving_systemctl
printf '%s\n' 'postgresql@18-main.service loaded active running PostgreSQL Cluster 18-main' \
    'apache2.service loaded reloading reload The Apache HTTP Server' \
    'cron.service loaded active running Regular background program processing daemon' \
    'ssh.service loaded active running OpenBSD Secure Shell server' \
    'postfix.service loaded activating auto-restart Postfix Mail Transport Agent' \
    'rspamd.service loaded failed failed rspamd' > "$T/active_units"
R="$T/root"
mkdir -p "$R/var/lib/postgresql/18/main" "$R/etc/postgresql/18/main" "$R/var/spool/postfix/maildrop" "$R/proc"
echo 18 > "$R/var/lib/postgresql/18/main/PG_VERSION"
echo "data_directory = '/var/lib/postgresql/18/main'" > "$R/etc/postgresql/18/main/postgresql.conf"
echo queued > "$R/var/spool/postfix/maildrop/m1"
mkdir -p "$R/var/www/html/s1/config" "$R/var/www/html/s1/uploads/large" "$R/var/www/html/s1/logs" "$R/var/www/html/s1/cache" \
    "$R/var/www/html/s1/storage" "$R/var/www/html/s1/backups" "$R/var/www/html/s1_test/logs" "$R/var/www/html/other/logs"
: > "$R/var/www/html/s1/config/Globalvars_site.php"
echo photo > "$R/var/www/html/s1/uploads/large/a.jpg"
ln -s a.jpg "$R/var/www/html/s1/uploads/large/b.jpg"
chmod 770 "$R/var/www/html/s1/uploads"
echo err > "$R/var/www/html/s1/logs/error.log"
echo t > "$R/var/www/html/s1_test/logs/t.log"
echo o > "$R/var/www/html/other/logs/o.log"
echo 11111111-aaaa-4bbb-8ccc-000000000001 > "$R/proc/boot_id"

echo "--- refusals: said all at once, nothing changed ---"
mv "$R/var/www/html/s1/cache" "$R/var/www/html/s1/cache.real"; ln -s cache.real "$R/var/www/html/s1/cache"
echo "data_directory = '/data/pg'" > "$R/etc/postgresql/18/main/postgresql.conf"
out="$(run migrate 2>&1)"; rc=$?
chk "a symlinked folder and a cluster outside /var/lib/postgresql: exit 1, both named" \
    "$rc|$(grep -c '/var/www/html/s1/cache is a symlink' <<< "$out")|$(grep -c 'cluster at /data/pg' <<< "$out")" "1|1|1"
chk "nothing made, nothing stopped" "$( [ -e "$R/etc/joinery/data_root" ] && echo made || echo none)|$(grep -c '^systemctl stop' "$LOG")" "none|0"
rm "$R/var/www/html/s1/cache"; mv "$R/var/www/html/s1/cache.real" "$R/var/www/html/s1/cache"
echo "data_directory = '/var/lib/postgresql/18/main'" > "$R/etc/postgresql/18/main/postgresql.conf"
figs root 100*G 90*G 10*G
out="$(run migrate 2>&1)"; rc=$?
chk "a root disk that cannot give a data root above its reserve: refused, nothing made" \
    "$rc|$(grep -c 'cannot hold this host' <<< "$out")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)" "1|1|none"
figs root 100*G 20*G 80*G
: > "$R/var/www/html/s1/uploads/.upgrade.lock"
flock "$R/var/www/html/s1/uploads/.upgrade.lock" sleep 30 & holder=$!
sleep 0.3
out="$(run migrate 2>&1)"; rc=$?
pkill -P "$holder" 2>/dev/null; kill "$holder" 2>/dev/null; wait "$holder" 2>/dev/null
chk "a site that is upgrading: refused, nothing made" \
    "$rc|$(grep -c 's1 is upgrading' <<< "$out")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)" "1|1|none"
mkdir -p "$R/var/lib/joinery/sites/s1"; : > "$R/var/lib/joinery/sites/s1/upgrade.lock"
flock "$R/var/lib/joinery/sites/s1/upgrade.lock" sleep 30 & holder=$!
sleep 0.3
out="$(run migrate 2>&1)"; rc=$?
pkill -P "$holder" 2>/dev/null; kill "$holder" 2>/dev/null; wait "$holder" 2>/dev/null
rm -r "${R:?}/var/lib/joinery/sites"
chk "upgrading by root's own lock: refused the same" \
    "$rc|$(grep -c 's1 is upgrading' <<< "$out")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)" "1|1|none"
echo "$R/var/www/html/s1/uploads/nfs" > "$T/othermounts"
out="$(run migrate 2>&1)"; rc=$?
rm -f "$T/othermounts"
chk "a mount inside a folder that moves: refused before anything stops" \
    "$rc|$(grep -c '/var/www/html/s1/uploads/nfs is mounted inside /var/www/html/s1/uploads' <<< "$out")|$(grep -c '^systemctl stop' "$LOG")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)" "1|1|0|none"
mv "$R/proc/boot_id" "$R/proc/boot_id.x"
out="$(run migrate 2>&1)"; rc=$?
mv "$R/proc/boot_id.x" "$R/proc/boot_id"
chk "no boot id to tell a later boot by: refused, nothing made (reviewer2 F2)" \
    "$rc|$(grep -c "boot's id .* cannot be read" <<< "$out")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)" "1|1|none"
out="$(run migrate 2M 2>&1)"; rc=$?
chk "a size that cannot hold the data with room: refused" "$rc|$(grep -c 'cannot hold this host' <<< "$out")" "1|1"
mkdir -p "$R/usr/local/lib/joinery-site-engine/6.1.4-aaaaaaaaaaaa" "$R/etc/containers"
ln -s 6.1.4-aaaaaaaaaaaa "$R/usr/local/lib/joinery-site-engine/current"
printf '[storage]\ndriver = "overlay"\ngraphroot = "/var/lib/containers/storage"\n' > "$R/etc/containers/storage.conf"
out="$(run migrate 2>&1)"; rc=$?
chk "a site container engine whose storage is off the data root: refused, nothing made" \
    "$rc|$(grep -c 'site container engine keeps its storage at /var/lib/containers/storage, off the data root' <<< "$out")|$( [ -e "$R/srv/joinery.img" ] && echo made || echo none)|$(grep -c '^systemctl stop' "$LOG")" "1|1|none|0"
rm -rf "${R:?}/usr/local/lib/joinery-site-engine" "${R:?}/etc/containers"

echo "--- the move ---"
: > "$LOG"
out="$(run migrate 2>&1)"; rc=$?
chk "exit 0, and says what moved" "$rc|$(grep -c 'onto the data root: 9 folder(s)' <<< "$out")" "0|1"
chk "the data root was made first: D7's first size" "$(grep -c "^fallocate -l $((25 * G)) " "$LOG")" "1"
chk "the converger's timer and path stop first, then a run waiting on the lock, then the running services in one go, one waiting for its next try with them; ssh and one that failed are not touched (reviewer2 F1)" \
    "$(grep '^systemctl stop ' "$LOG" | grep -v '\.mount' | paste -sd'|')" \
    "systemctl stop joinery-host-converger.timer joinery-host-converger.path|systemctl stop joinery-host-converger.service|systemctl stop postgresql@18-main.service apache2.service cron.service postfix.service"
chk "held down for the move (masked, with logrotate and unattended upgrades), unmasked before they start (reviewer2 F4)" \
    "$(grep -e '^systemctl mask' -e '^systemctl unmask' -e '^systemctl start postgresql' "$LOG" | paste -sd'|')" \
    "systemctl mask --runtime postgresql@18-main.service apache2.service cron.service postfix.service logrotate.service apt-daily-upgrade.service joinery-host-converger.service|systemctl unmask --runtime postgresql@18-main.service apache2.service cron.service postfix.service logrotate.service apt-daily-upgrade.service joinery-host-converger.service|systemctl start postgresql@18-main.service"
chk "and started again after the mounts, the target first, the converger's timer and path last" \
    "$(grep -e '^systemctl start' "$LOG" | grep -v '\.mount' | tail -n 6 | cut -d' ' -f3- | paste -sd,)" \
    "joinery-data.target,postgresql@18-main.service,apache2.service,cron.service,postfix.service,joinery-host-converger.timer joinery-host-converger.path"
chk "every place recorded: the packages, the site's six folders, the test site's logs" \
    "$(grep -c -e '^postgresql /var/lib/postgresql$' -e '^mail/postfix /var/spool/postfix$' -e '^sites/s1/' -e '^sites/s1_test/logs ' "$B")" "9"
chk "the data is where it was, read through its mount" \
    "$(cat "$R/var/lib/postgresql/18/main/PG_VERSION")|$(cat "$R/var/spool/postfix/maildrop/m1")|$(cat "$R/var/www/html/s1/uploads/large/a.jpg")|$(cat "$R/var/www/html/s1_test/logs/t.log")" "18|queued|photo|t"
chk "and on the data root, a symlink kept a symlink, the folder's mode kept" \
    "$(cat "$R/srv/joinery/sites/s1/uploads/large/a.jpg")|$(readlink "$R/srv/joinery/sites/s1/uploads/large/b.jpg")|$(stat -c %a "$R/srv/joinery/sites/s1/uploads")" "photo|a.jpg|770"
chk "a folder the site lacked (static_files) is made and mounted too" "$(readlink "$R/var/www/html/s1/static_files")" "$R/srv/joinery/sites/s1/static_files"
chk "made like the folders the site had: uploads' mode, not root's 755 (reviewer2 F6)" "$(stat -c %a "$R/srv/joinery/sites/s1/static_files")" "770"
chk "a directory that is not a site is left alone" "$( [ -L "$R/var/www/html/other/logs" ] && echo moved || cat "$R/var/www/html/other/logs/o.log")|$(grep -c other "$B")" "o|0"
chk "the copies from before kept at /srv/joinery.old, root's only" \
    "$(cat "$R/srv/joinery.old/sites/s1/uploads/large/a.jpg")|$(cat "$R/srv/joinery.old/postgresql/18/main/PG_VERSION")|$(stat -c %a "$R/srv/joinery.old")" "photo|18|700"
chk "the boot that moved them recorded; check 0; status says they are kept" \
    "$(grep -c '^boot=11111111-aaaa-4bbb-8ccc-000000000001$' "$R/etc/joinery/data_root_migrated")|$(run check >/dev/null 2>&1; echo $?)|$(run status 2>&1 | grep -c 'kept at /srv/joinery.old')" "1|0|1"
: > "$LOG"
out="$(run migrate 2>&1)"; rc=$?
chk "run again: nothing to move, nothing stopped" "$rc|$out|$(grep -c '^systemctl stop' "$LOG")" "0|This host keeps no data off the data root; nothing to move|0"

echo "--- the copies from before go after a reboot ---"
run tick >/dev/null 2>&1
chk "a tick on the same boot keeps them" "$( [ -d "$R/srv/joinery.old" ] && echo kept)" "kept"
echo 22222222-aaaa-4bbb-8ccc-000000000002 > "$R/proc/boot_id"
out="$(run tick 2>&1)"; rc=$?
chk "a tick on a later boot, check passing: removed, and said" \
    "$rc|$( [ -e "$R/srv/joinery.old" ] && echo kept || echo gone)|$( [ -e "$R/etc/joinery/data_root_migrated" ] && echo rec || echo none)|$(grep -c 'copies from before the move (/srv/joinery.old) are removed' <<< "$out")" "0|gone|none|1"

echo "--- a move that does not finish puts everything back ---"
mkdir -p "$R/var/www/html/s5/config" "$R/var/www/html/s5/uploads" "$R/var/www/html/s5/logs"
: > "$R/var/www/html/s5/config/Globalvars_site.php"
echo five > "$R/var/www/html/s5/uploads/f.jpg"; echo log5 > "$R/var/www/html/s5/logs/e.log"
echo var-www-html-s5-logs.mount > "$T/bind_fail"
mkdir -p "$R/srv/joinery/sites/s5/uploads"
: > "$LOG"
out="$(run migrate 2>&1)"; rc=$?
chk "a mount that does not take: exit 1, and says nothing was moved" "$rc|$(grep -c 'Nothing was moved: this host keeps its data where it did' <<< "$out")" "1|1"
chk "the folders that had mounted are unmounted, and every folder is its own again" \
    "$(grep -c '^systemctl stop var-www-html-s5-' "$LOG")|$( [ -L "$R/var/www/html/s5/uploads" ] && echo link || cat "$R/var/www/html/s5/uploads/f.jpg")|$(cat "$R/var/www/html/s5/logs/e.log")" "4|five|log5"
chk "not recorded, its copies on the data root (one in a place that was there empty, reviewer2 F5) and aside are gone, the moved record too" \
    "$(grep -c s5 "$B")|$( [ -e "$R/srv/joinery/sites/s5/uploads" ] && echo kept || echo gone)|$( [ -e "$R/srv/joinery.old" ] && echo kept || echo gone)|$( [ -e "$R/etc/joinery/data_root_migrated" ] && echo rec || echo none)" "0|gone|gone|none"
chk "the services started again; s1's mounts untouched; check 0" \
    "$(grep -c '^systemctl start apache2.service cron.service$' "$LOG")|$(cat "$R/var/www/html/s1/uploads/large/a.jpg")|$(run check >/dev/null 2>&1; echo $?)" "1|photo|0"
chk "a site added since the first move stops only the web stack and cron, never PostgreSQL" \
    "$(grep '^systemctl stop ' "$LOG" | grep -v -e '\.mount' -e converger | head -n 1)" "systemctl stop apache2.service cron.service"
rm -f "$T/bind_fail"
out="$(run migrate 2>&1)"; rc=$?
chk "once it will mount: exit 0, and only s5 moves" "$rc|$(grep -c 'onto the data root: 6 folder(s)' <<< "$out")|$(cat "$R/var/www/html/s5/uploads/f.jpg")" "0|1|five"

echo "--- Docker's data-root ---"
stub dockerd 'exit 0'
# docker: one container running, stopped and started by name.
stub docker '[ "$1" = exec ] && { echo "docker exec $2 $6" >> "$GATE_LOG"; [ "$6" = joinery-agent-hold ] && [ -f "$GATE_LOG.hold_rc" ] && exit "$(cat "$GATE_LOG.hold_rc")"; exit 0; }
echo "docker $*" >> "$GATE_LOG"; case "$1" in ps) echo s9site ;; stop) [ ! -f "$GATE_LOG.no_stop" ] || exit 1 ;; esac; exit 0'
mkdir -p "$R/var/lib/docker/volumes/s9_uploads/_data" "$R/etc/docker"
echo vol > "$R/var/lib/docker/volumes/s9_uploads/_data/v.jpg"
echo '{"log-driver": "json-file"}' > "$R/etc/docker/daemon.json"
printf '%s\n' 'docker.service loaded active running Docker' 'docker.socket loaded active running Docker Socket' \
    'containerd.service loaded active running containerd' > "$T/active_units"
: > "$LOG"; touch "$LOG.no_stop"
out="$(run migrate 2>&1)"; rc=$?
chk "a container that does not stop: nothing moved, and the agent in each goes on" \
    "$rc|$(grep -c 'not every container stopped' <<< "$out")|$(cat "$R/var/lib/docker/volumes/s9_uploads/_data/v.jpg")|$(grep -E '^docker (exec|stop|start)' "$LOG" | paste -sd'|')" \
    "1|1|vol|docker exec s9site joinery-agent-hold|docker stop -t 60 s9site|docker start s9site|docker exec s9site joinery-agent-release"
rm -f "$LOG.no_stop"; : > "$LOG"; echo 75 > "$LOG.hold_rc"
out="$(run migrate 2>&1)"; rc=$?
chk "an agent with a job in hand: refused, no container stopped, nothing moved" \
    "$rc|$(grep -c 'the agent in s9site has a job in hand' <<< "$out")|$(grep -c '^docker stop' "$LOG")|$(cat "$R/var/lib/docker/volumes/s9_uploads/_data/v.jpg")" "1|1|0|vol"
echo 126 > "$LOG.hold_rc"; : > "$LOG"
out="$(run migrate 2>&1)"; rc=$?
chk "exit 0: Docker's data on the data root, a container that answers no exec being no reason to stop" "$rc|$(cat "$R/srv/joinery/docker/volumes/s9_uploads/_data/v.jpg")" "0|vol"
chk "its containers stopped by Docker first, then Docker, then containerd last" \
    "$(grep -e '^docker stop' -e '^systemctl stop' "$LOG" | grep -v converger | paste -sd'|')" "docker stop -t 60 s9site|systemctl stop docker.service docker.socket|systemctl stop containerd.service"
chk "the agent in each held between two jobs before that stop" "$(grep -E '^docker (exec|stop)' "$LOG" | paste -sd'|')" "docker exec s9site joinery-agent-hold|docker stop -t 60 s9site"
rm -f "$LOG.hold_rc"
chk "and the containers that were running started again after Docker" \
    "$(grep -e '^docker start' -e '^systemctl start docker.service' "$LOG" | paste -sd'|')" "systemctl start docker.service|docker start s9site"
chk "daemon.json: data-root set, every other key kept" \
    "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("data-root"), d.get("log-driver"))' "$R/etc/docker/daemon.json")" "/srv/joinery/docker json-file"
chk "the old data-root kept aside, not bound" \
    "$(cat "$R/srv/joinery.old/docker/volumes/s9_uploads/_data/v.jpg")|$( [ -e "$R/var/lib/docker" ] && echo there || echo gone)|$(grep -c docker "$B")" "vol|gone|0"
out="$(run migrate 2>&1)"; rc=$?
chk "run again: nothing to move" "$rc|$out" "0|This host keeps no data off the data root; nothing to move"
rm -f "$T/bin/dockerd" "$T/bin/docker" "$T/active_units"

echo "=== a device ==="
rm -rf "$T/root/etc/joinery" "$T/root/etc/fstab" "$T/root/srv/joinery.img" "$T/root/srv/joinery" "$SD" "$T/root/run"
unmount; : > "$LOG"; echo $((50 * G)) > "$T/devsize"
out="$(run create /dev/sdb 2>&1)"; rc=$?
chk "create on a device: exit 0, formatted 32 MiB short of its end (an in-place encrypt's header), recorded with its UUID" \
    "$rc|$(grep -c "^mkfs.xfs -q -n ftype=1 -s size=4096 -d size=$(( 50 * G - 32 * 1024 * 1024 )) /dev/sdb$" "$LOG")|$(grep -c '^backing=device$' "$T/root/etc/joinery/data_root")|$(grep -c '^uuid=0b9c5a6e-1111-4222-8333-944455556666$' "$T/root/etc/joinery/data_root")" "0|1|1|1"
chk "fstab mounts it by UUID, prjquota, nofail; no loop, no direct I/O unit" \
    "$(grep -c '^UUID=0b9c5a6e-1111-4222-8333-944455556666 /srv/joinery xfs prjquota,nofail 0 0$' "$T/root/etc/fstab")|$(grep -c '^fallocate' "$LOG")|$( [ -e "$SD/joinery-data-dio.service" ] && echo dio || echo none)" "1|0|none"
figs data 50*G 45*G 5*G
echo $((50 * G)) > "$T/devsize"
mkdir -p "$T/root/dev/disk/by-uuid"; : > "$T/root/dev/disk/by-uuid/0b9c5a6e-1111-4222-8333-944455556666"
stub blockdev 'echo "blockdev $*" >> "$GATE_LOG"; cat "$GATE_T/devsize" 2>/dev/null' 
: > "$LOG"; run tick >/dev/null 2>&1
chk "tick never asks for more than the device holds" "$(grep -c -e xfs_growfs -e '^fallocate' "$LOG")" "0"
chk "and reads the device by its UUID, which a reboot cannot rename (reviewer2 F8)" \
    "$(grep -c '^blockdev --getsize64 /dev/disk/by-uuid/0b9c5a6e-1111-4222-8333-944455556666$' "$LOG")" "1"
echo $((80 * G)) > "$T/devsize"
out="$(run tick 2>&1)"
chk "once the provider has grown it, the filesystem follows, to 32 MiB short of its end" "$(grep -c "^xfs_growfs -D $(( (80 * G - 32 * 1024 * 1024) / 4096 )) $T/root/srv/joinery$" "$LOG")" "1"
out="$(run grow 90G 2>&1)"; rc=$?
chk "grow SIZE on a device is refused: the provider grows it" "$rc|$(grep -c 'when its provider grows the device' <<< "$out")" "1|1"


echo
chk "the log move never restarts a unit whose restart stops every site (podman-restart.service, docker.service; WP8 review G8)" \
    "$(sed -n '/^reopen_logs() {/,/^}/p' "$SCRIPT" | grep -c '^ *podman-restart.service|docker.service)$')|$(sed -n '/^reopen_logs() {/,/^}/p' "$SCRIPT" | grep -c 'and is not restarted (that would stop every site)')" "1|1"

echo "=== install.sh server: data root before its packages, PHP-FPM's wait written once PHP is in ==="
INST="$(dirname "$SCRIPT")/install.sh"
order="$(sed -n '/^do_server_setup() {/,/^}/p' "$INST" | grep -n -e 'apt_update && apt upgrade -y' -e 'server_data_root "\$DATA_ROOT"' -e 'Installing essential packages' -e 'PHP installation completed' -e 'joinery_data_root.sh" units' | cut -d: -f1 | paste -sd' ')"
read -r o_up o_dr o_ess o_php o_units <<< "$order"
chk "in do_server_setup: system update, data root, first package, PHP, units, in that order" \
    "$(( o_up < o_dr && o_dr < o_ess && o_ess < o_php && o_php < o_units ))" "1"

echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
