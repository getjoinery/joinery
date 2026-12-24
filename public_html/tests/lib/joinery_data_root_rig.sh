# shellcheck shell=bash
# What the two data-root gates share (joinery_data_root_gate.sh, joinery_data_root_encryption_gate.sh):
# a scratch root in $T with the system's commands stubbed, each call logged in $LOG, and the
# helpers chk, stub, figs, run and unmount. Sourced, with ROOT_DIR set to the site root.
#
# @version 1.0

SCRIPT="$ROOT_DIR/maintenance_scripts/install_tools/joinery_data_root.sh"
G=$((1024 * 1024 * 1024))

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed + 1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed + 1)); fi
}

# Unprivileged only: as root the scripts ignore the fixture and the stubs would
# report a real /etc/fstab and real units rewritten as success.
if [ "$(id -u)" = "0" ]; then echo "  SKIP: this gate runs unprivileged"; echo "RESULT: PASS 0 0"; exit 0; fi

T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin" "$T/root/etc" "$T/root/srv" "$T/root/lib/systemd/system"
LOG="$T/log"; : > "$LOG"
export GATE_LOG="$LOG" GATE_T="$T"

stub() { printf '#!/bin/bash\n%s\n' "$2" > "$T/bin/$1"; chmod 755 "$T/bin/$1"; }
# fallocate makes a sparse file of the asked length, so stat reads the size.
stub fallocate 'echo "fallocate $*" >> "$GATE_LOG"; truncate -s "$2" "$3"'
stub mkfs.xfs 'echo "mkfs.xfs $*" >> "$GATE_LOG"'
stub mount 'echo "mount $*" >> "$GATE_LOG"; touch "$GATE_T/mounted"'
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"'
stub apt-get 'echo "apt-get $*" >> "$GATE_LOG"'
stub xfs_growfs 'echo "xfs_growfs $*" >> "$GATE_LOG"'
stub losetup 'echo "losetup $*" >> "$GATE_LOG"; case "$*" in *-j*) echo /dev/loop7 ;; esac'
stub blockdev 'cat "$GATE_T/devsize" 2>/dev/null'
# blkid -p: 0 when the device carries something; -s UUID: the new filesystem's.
stub blkid 'case "$1" in -p) [ -f "$GATE_T/dev_has_fs" ] && exit 0; exit 2 ;; -s) echo 0b9c5a6e-1111-4222-8333-944455556666 ;; esac'
# findmnt: the data root when mounted; a stranger at the mount point when told.
stub findmnt 'case "$*" in
  *"-S "*) exit 1 ;;
  *FSTYPE,OPTIONS*) [ -f "$GATE_T/mounted" ] || exit 1; echo "$(cat "$GATE_T/fstype" 2>/dev/null || echo xfs) rw,relatime,$(cat "$GATE_T/opts" 2>/dev/null || echo prjquota)" ;;
  *"--mountpoint $GATE_T/root/srv/joinery") { [ -f "$GATE_T/mounted" ] || [ -f "$GATE_T/stranger" ]; } || exit 1; echo /srv/joinery ;;
  *--mountpoint*) p="${@: -1}"; grep -qxF "$p" "$GATE_T/othermounts" 2>/dev/null || exit 1; echo "$p" ;;
  *) cat "$GATE_T/othermounts" 2>/dev/null; { [ -f "$GATE_T/mounted" ] || [ -f "$GATE_T/stranger" ]; } || exit 1; echo /srv/joinery ;;
esac'
# df: figures by filesystem, "size used avail" in bytes.
stub df 'p="${@: -1}"; echo "1B-blocks Used Avail"; case "$p" in */srv/joinery) cat "$GATE_T/fig_data" ;; *) cat "$GATE_T/fig_root" ;; esac'
# du: the image is whole, as fallocate makes it (the stub's file is sparse),
# unless a discard has punched holes in it; anything else is the real du.
stub du 'p="${@: -1}"; case "$p" in *joinery.img) if [ -f "$GATE_T/holes" ]; then printf "%s\t%s\n" $(( $(stat -c %s "$p") / 2 )) "$p"; else printf "%s\t%s\n" "$(stat -c %s "$p")" "$p"; fi ;; *) exec /usr/bin/du "$@" ;; esac'

figs() { echo "$(( $2 )) $(( $3 )) $(( $4 ))" > "$T/fig_$1"; }
run() { PATH="$T/bin:$PATH" JOINERY_HOST_ROOT="$T/root" bash "$SCRIPT" "$@"; }
# This machine's own filesystem is never what a check reads.
stub xfs_info 'exit 1'
unmount() { rm -f "$T/mounted"; }
# chattr and lsattr as on a filesystem that has the immutable flag: +i is
# recorded, and lsattr reads it back. Unprivileged, the real chattr cannot set it.
imm_stubs() {
    stub chattr 'echo "chattr $*" >> "$GATE_LOG"; [ "$1" = "+i" ] && echo "$2" >> "$GATE_T/immutable"; exit 0'
    stub lsattr 'p="${@: -1}"; if grep -qxF "$p" "$GATE_T/immutable" 2>/dev/null; then echo "----i---------e------- $p"; else echo "--------------e------- $p"; fi'
}
no_imm_stubs() { rm -f "$T/bin/chattr" "$T/bin/lsattr" "$T/immutable"; }

# A 100 GiB root disk with 80 free: its reserve is 15 GiB, so it can give 65.
figs root 100*G 20*G 80*G
SD="$T/root/etc/systemd/system"

# list-units: the services in the states asked for; a mount start can be made to fail for
# one unit named in bind_fail. With hide_on_mount, a mount over a folder that
# holds files hides them under hidden/, as a real mount does.
moving_systemctl() {
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"
case "$1" in
  list-units) shift; pats=(); st=; for a in "$@"; do case "$a" in --state=*) st=",${a#--state=}," ;; -*) ;; *) pats+=("$a") ;; esac; done
    while read -r u rest; do
      [ -n "$u" ] || continue
      read -r _ up _ <<< "$rest"; case "$st" in ""|*",$up,"*) ;; *) continue ;; esac
      if [ ${#pats[@]} -eq 0 ]; then echo "$u $rest"; continue; fi
      for p in "${pats[@]}"; do case "$u" in $p) echo "$u $rest"; break ;; esac; done
    done < "$GATE_T/active_units" 2>/dev/null; exit 0 ;;
esac
case "$1 $2" in
  "start "*.mount|"stop "*.mount)
    mkdir -p "$GATE_T/active"
    if [ "$1" = start ]; then
      f="$GATE_T/root/etc/systemd/system/$2"; [ -f "$f" ] || exit 5
      what="$(sed -n "s/^What=//p" "$f")"; where="$(sed -n "s/^Where=//p" "$f")"
      grep -qxF "$2" "$GATE_T/bind_fail" 2>/dev/null && exit 1
      if [ -f "$GATE_T/hide_on_mount" ] && [ -d "$GATE_T/root$where" ] && [ ! -L "$GATE_T/root$where" ]; then
        mkdir -p "$(dirname "$GATE_T/hidden$where")"; mv "$GATE_T/root$where" "$GATE_T/hidden$where"
      fi
      echo "$where $(stat -c %a "$GATE_T/hidden$where" 2>/dev/null || stat -c %a "$GATE_T/root$where")" >> "$GATE_T/mode_at_mount"
      rmdir "$GATE_T/root$where" 2>/dev/null; ln -sfn "$GATE_T/root$what" "$GATE_T/root$where"
      echo "$where" > "$GATE_T/active/$2"
    else
      [ -f "$GATE_T/active/$2" ] || exit 5
      where="$(cat "$GATE_T/active/$2")"; rm -f "$GATE_T/active/$2"
      rm -f "$GATE_T/root$where"; mkdir -p "$GATE_T/root$where"; chmod 000 "$GATE_T/root$where"
    fi ;;
esac
exit 0'
}
