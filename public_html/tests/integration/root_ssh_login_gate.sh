#!/bin/bash
# @joinery-test
# name: root_ssh_login
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/install.sh]
#
# What install.sh server and install.sh docker do to SSH login
# (confirm_sealed_install, ssh_login_kept, derive_ssh_access,
# configure_ssh_access; specs/remove_emergency_root_access.md Part C), against
# a fixture /etc/ssh and a stand-in sshd:
#
#   - by default SSH login is off for every account: PermitRootLogin no and
#     DenyUsers *, with root holding keys, without, and under sudo alike
#   - the note comes first and names --keep-root-login; at a terminal the run
#     goes on only on Confirm, and stops with nothing changed otherwise; with
#     -y or no terminal it is printed and nothing is asked
#   - root with no password adds the console line
#   - --keep-root-login: no note; key-only when root holds keys, off under
#     sudo, left as it is when root's password is the only way in, and this
#     script's settings from an earlier run are taken away
#   - a server whose first boot kept root key login is treated the same way
#   - with no Include in sshd_config the settings go first in the main file,
#     in a block of their own, and a later kept run takes the block out
#   - a configuration sshd -t refuses is put back as it was
#   - inside a container nothing is touched and nothing is said
#   - install.sh server and both paths of install.sh docker ask first and run
#     it, and do_server_setup (which the base image hashes) holds no sshd step

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
INSTALL="$ROOT/maintenance_scripts/install_tools/install.sh"
T=$(mktemp -d) || { echo "mktemp failed"; exit 1; }
[ -n "$T" ] && [ -d "$T" ] && [ "$T" != "/" ] || { echo "no scratch dir"; exit 1; }
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

# The functions and the print helpers they use, alone.
FN="$T/fn.sh"
for f in print_info print_step print_success print_warning print_error ssh_login_kept root_has_no_password \
         confirm_sealed_install derive_ssh_access configure_ssh_access; do
    awk "/^${f}\\(\\) \\{/,/^}\$/" "$INSTALL" >> "$FN"
done
chk "every function under test was found in install.sh" "$(grep -c '^[a-z_]*() {$' "$FN")" "10"

# A fresh fixture /etc/ssh. Args: include|noinclude, keys|nokeys.
fixture() {
    rm -rf "${T:?}/etc" "${T:?}/root"; mkdir -p "$T/etc/sshd_config.d" "$T/root"
    {
        [ "$1" = include ] && echo 'Include /etc/ssh/sshd_config.d/*.conf'
        echo '#PermitRootLogin prohibit-password'
        echo '#MaxAuthTries 6'
    } > "$T/etc/sshd_config"
    [ "$2" = keys ] && echo 'ssh-ed25519 AAAAC3Nza fixture' > "$T/root/authorized_keys"
    : > "$T/calls"
}
# One call of WHAT (configure_ssh_access or confirm_sealed_install) on the
# fixture as it stands, stdin not a terminal. Then VAR=VALUE settings.
call() {
    local what="$1"; shift
    (
        RED='' GREEN='' YELLOW='' BLUE='' NC=''
        QUIET_MODE=0 ASSUME_YES=0 KEEP_ROOT_LOGIN=0 STUB_SSHD_RC=0 IN_CONTAINER=1
        export ROOT_PASSWD_STATUS=P
        unset SUDO_USER
        for kv in "$@"; do eval "$kv"; done
        export SSHD_ETC="$T/etc" ROOT_AUTHORIZED_KEYS="$T/root/authorized_keys"
        is_docker() { [ "$IN_CONTAINER" -eq 0 ]; }
        service_restart() { echo "restart $1" >> "$T/calls"; }
        sshd() { echo "sshd $*" >> "$T/calls"; return "$STUB_SSHD_RC"; }
        . "$FN"
        $what
    ) < /dev/null > "$T/out" 2>&1
}
run() { local i="$1" k="$2"; shift 2; fixture "$i" "$k"; call configure_ssh_access "$@"; }
DROPIN="00-joinery-root-login.conf"
dropin() { grep -v '^#' "$T/etc/sshd_config.d/$DROPIN" 2>/dev/null | paste -sd'|' | grep . || echo none; }
block() { sed -n '/^# joinery install: begin$/,/^# joinery install: end$/p' "$T/etc/sshd_config" | paste -sd'|' | grep . || echo none; }
# Every DenyUsers value sshd would read, main file and drop-ins.
denyusers() { cat "$T/etc/sshd_config" "$T/etc/sshd_config.d"/*.conf 2>/dev/null | grep -i '^DenyUsers' | paste -sd'|' | grep . || echo none; }
said() { grep -c -- "$1" "$T/out"; }
SEALED='PermitRootLogin no|DenyUsers *'

echo "=== The default: SSH login off for every account ==="
run include keys
chk "root holding keys: root off and every account refused" "$(dropin)" "$SEALED"
chk "  sshd reads exactly one DenyUsers value, *" "$(denyusers)" "DenyUsers *"
chk "  no setting line carries a comment" "$(grep -c '^[A-Za-z].*#' "$T/etc/sshd_config.d/$DROPIN")" "0"
chk "  checked with sshd -t, then sshd restarted" "$(tr '\n' '|' < "$T/calls")" "sshd -t|restart ssh|"
chk "  and the run says the console still logs in, and names the flag" "$(said "SSH login is now off for every account. Your provider's web console still logs in as root")|$(said 're-run with --keep-root-login')" "1|1"
chk "  the rest of the hardening applies" "$(grep -c '^MaxAuthTries 3$' "$T/etc/sshd_config")" "1"
run include nokeys
chk "root's password the only way in: the same" "$(dropin)" "$SEALED"
run include keys 'SUDO_USER=alice'
chk "under sudo: the same, that account included" "$(dropin)|$(said 'keeps its own SSH access')" "$SEALED|0"
run include keys 'ROOT_PASSWD_STATUS=L'
chk "root with no password: the closing line leaves the console out" "$(said 'SSH login is now off for every account')|$(said 'web console')" "1|0"

echo "=== The note ==="
fixture include keys; call confirm_sealed_install
chk "no terminal: the note is printed, in order, and nothing is asked" \
    "$(grep -n -e '^NOTE: Joinery is intended to have the entire OS to itself and to run sealed.$' -e '^At the end of the install, ssh login to this Linux OS will be disabled.$' -e '^To keep ssh login, stop here and run the install again with --keep-root-login.$' "$T/out" | cut -d: -f1 | paste -sd,)|$(said "Type 'Confirm'")" "2,3,4|0"
chk "  and nothing is changed by it" "$(dropin)|$(wc -l < "$T/calls")" "none|0"
fixture include keys; call confirm_sealed_install 'ASSUME_YES=1'
chk "-y: printed, not asked" "$(said '^NOTE: Joinery')|$(said "Type 'Confirm'")" "1|0"
fixture include keys; call confirm_sealed_install 'ROOT_PASSWD_STATUS=NP'
chk "root with no password: the console line, after the second" "$(grep -n 'Root has no password on this machine, so its console will not let you in either.' "$T/out" | cut -d: -f1)" "4"
fixture include keys; call confirm_sealed_install 'ROOT_PASSWD_STATUS=P'
chk "  root with a password: no such line" "$(said 'Root has no password')" "0"
fixture include keys; call confirm_sealed_install 'KEEP_ROOT_LOGIN=1'
chk "--keep-root-login: no note" "$(wc -c < "$T/out")" "0"
fixture include keys; call confirm_sealed_install 'IN_CONTAINER=0'
chk "inside a container: no note" "$(wc -c < "$T/out")" "0"

# With a terminal: the answer typed. Args: the answer, then a setting.
asked() {
    fixture include keys
    cat > "$T/asked.sh" <<SH
RED='' GREEN='' YELLOW='' BLUE='' NC=''
QUIET_MODE=0 ASSUME_YES=0 KEEP_ROOT_LOGIN=0; unset SUDO_USER
export SSHD_ETC="$T/etc" ROOT_AUTHORIZED_KEYS="$T/root/authorized_keys" ROOT_PASSWD_STATUS=P
is_docker() { return 1; }; service_restart() { :; }; sshd() { return 0; }
. "$FN"; $2
confirm_sealed_install; echo "WENT_ON"; configure_ssh_access
SH
    printf '%s\n' "$1" | script -qec "bash $T/asked.sh" /dev/null > "$T/out" 2>&1
    echo $? > "$T/rc"
}
if command -v script > /dev/null 2>&1; then
    asked 'Confirm' ''
    chk "at a terminal, Confirm: asked, and the install seals" "$(said "Type 'Confirm' to continue.")|$(said WENT_ON)|$(dropin)" "1|1|$SEALED"
    asked 'confirm' ''
    chk "  in any letter case" "$(said WENT_ON)|$(dropin)" "1|$SEALED"
    for wrong in '' 'y' 'yes'; do
        asked "$wrong" ''
        chk "  '${wrong}': stops with exit 1, nothing changed, and names the flag" "$(cat "$T/rc")|$(said WENT_ON)|$(dropin)|$(said 'Nothing was changed. To install and keep SSH login, run again with --keep-root-login.')" "1|0|none|1"
    done
    asked 'no' 'ASSUME_YES=1'
    chk "  -y at a terminal: not asked" "$(said "Type 'Confirm'")|$(said WENT_ON)" "0|1"
else
    echo "  SKIP: no script(1) here to give the question a terminal"
fi

echo "=== --keep-root-login: the older rules ==="
run include keys 'KEEP_ROOT_LOGIN=1'
chk "root holding keys: key-only, nobody refused" "$(dropin)|$(denyusers)|$(said 'SSH login is now off')" "PermitRootLogin prohibit-password|none|0"
run include nokeys 'KEEP_ROOT_LOGIN=1' 'SUDO_USER=alice'
chk "under sudo: root off, that account keeps its access" "$(dropin)|$(said "as 'alice' - that account keeps its own SSH access")" "PermitRootLogin no|1"
run include nokeys 'KEEP_ROOT_LOGIN=1'
chk "root's password the only way in: no drop-in, and the run says it is left on" "$(dropin)|$(said 'root password login is the only way into this server')" "none|1"
run include nokeys
call configure_ssh_access 'KEEP_ROOT_LOGIN=1'
chk "  a sealed machine run again with the flag: the earlier drop-in is removed, and said" "$(dropin)|$(said "Removed this script's SSH login settings from an earlier run")" "none|1"
run include keys 'KEEP_ROOT_LOGIN=1'
call configure_ssh_access
chk "a kept machine run again without the flag: sealed" "$(dropin)" "$SEALED"

echo "=== A server whose first boot kept root key login ==="
managed() { printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPermitRootLogin %s\nMaxAuthTries 3\n' "$1" > "$T/etc/sshd_config.d/00-joinery-agent-managed.conf"; }
fixture include keys; managed prohibit-password; call configure_ssh_access 'ASSUME_YES=1'
chk "keys given: root keeps key login and no DenyUsers is written" "$(dropin)|$(denyusers)" "PermitRootLogin prohibit-password|none"
fixture include keys; managed prohibit-password; call confirm_sealed_install 'ASSUME_YES=1'
chk "  and no note is printed" "$(wc -c < "$T/out")" "0"
fixture include nokeys; managed no; call configure_ssh_access 'ASSUME_YES=1'
chk "no keys given: sealed like any other" "$(dropin)" "$SEALED"

echo "=== No Include: the main file ==="
run noinclude keys
chk "a block of their own, first in sshd_config, and no drop-in" "$(head -n 4 "$T/etc/sshd_config" | paste -sd'|')|$(dropin)" "# joinery install: begin|PermitRootLogin no|DenyUsers *|# joinery install: end|none"
chk "  one DenyUsers value, and the line that was there is untouched" "$(denyusers)|$(grep -c '^#PermitRootLogin prohibit-password$' "$T/etc/sshd_config")" "DenyUsers *|1"
call configure_ssh_access
chk "  a second sealed run leaves one block" "$(grep -c '^# joinery install: begin$' "$T/etc/sshd_config")|$(denyusers)" "1|DenyUsers *"
call configure_ssh_access 'KEEP_ROOT_LOGIN=1'
chk "  a kept run then puts its own line in the block and refuses nobody" "$(block)|$(denyusers)" "# joinery install: begin|PermitRootLogin prohibit-password|# joinery install: end|none"
run noinclude nokeys
call configure_ssh_access 'KEEP_ROOT_LOGIN=1'
chk "  with nothing to set, the block is taken out and said" "$(block)|$(said "Removed this script's SSH login settings from an earlier run")" "none|1"

echo "=== Half a block is never deleted from ==="
run noinclude keys
sed -i '/^# joinery install: end$/d' "$T/etc/sshd_config"
lines_before="$(wc -l < "$T/etc/sshd_config")"
call configure_ssh_access
chk "a begin line with no end: nothing below it is lost, and it is said" "$(grep -c '^MaxAuthTries 3$' "$T/etc/sshd_config")|$(grep -c '^#PermitRootLogin prohibit-password$' "$T/etc/sshd_config")|$(said "holds half of this script's SSH login block")" "1|1|1"
chk "  the new block goes first and the file only grew" "$(head -n 1 "$T/etc/sshd_config")|$([ "$(wc -l < "$T/etc/sshd_config")" -gt "$lines_before" ] && echo grew)" "# joinery install: begin|grew"
call configure_ssh_access 'KEEP_ROOT_LOGIN=1'
chk "  a later run rewrites its own whole block and still loses nothing" "$(head -n 3 "$T/etc/sshd_config" | paste -sd'|')|$(grep -c '^MaxAuthTries 3$' "$T/etc/sshd_config")" "# joinery install: begin|PermitRootLogin prohibit-password|# joinery install: end|1"
run noinclude keys
sed -i '/^# joinery install: begin$/d' "$T/etc/sshd_config"
call configure_ssh_access
chk "an end line with no begin: left alone too" "$(grep -c '^MaxAuthTries 3$' "$T/etc/sshd_config")|$(said "holds half of this script's SSH login block")" "1|1"

echo "=== A configuration sshd refuses is put back ==="
run include keys 'STUB_SSHD_RC=1'
chk "the drop-in is removed, said, and no 'now off'" "$(dropin)|$(said 'sshd refused the SSH login settings')|$(said 'SSH login is now off')" "none|1|0"
run include keys 'KEEP_ROOT_LOGIN=1'
call configure_ssh_access 'STUB_SSHD_RC=1'
chk "an earlier run's drop-in is put back as it was" "$(dropin)" "PermitRootLogin prohibit-password"
run noinclude keys 'STUB_SSHD_RC=1'
chk "the main file gets no block, the rest of the hardening kept" "$(block)|$(grep -c '^MaxAuthTries 3$' "$T/etc/sshd_config")" "none|1"

echo "=== Inside a container ==="
run include keys 'IN_CONTAINER=0'
chk "nothing is touched and sshd is not restarted" "$(dropin)|$(grep -c '^#MaxAuthTries 6$' "$T/etc/sshd_config")|$(wc -l < "$T/calls")" "none|1|0"

echo "=== Its callers ==="
dock="$(awk '/^do_docker_install\(\) \{/,/^}$/' "$INSTALL")"
chk "install.sh docker takes --keep-root-login" "$(grep -c -- '--keep-root-login) KEEP_ROOT_LOGIN=1 ;;' <<< "$dock")" "1"
chk "asks first, straight after its options and before any other step" "$(grep -A1 '^    done$' <<< "$dock" | sed -n 2p | tr -d ' ')" "confirm_sealed_install"
chk "and runs it on both its paths" "$(grep -c '^ *configure_ssh_access$' <<< "$dock")" "2"
chk "as does install.sh docker --site-engine" "$(awk '/^do_site_engine_host\(\) \{/,/^}$/' "$INSTALL" | grep -c '^ *configure_ssh_access$')" "1"
srv="$(awk '/^do_server\(\) \{/,/^}$/' "$INSTALL")"
chk "install.sh server takes it and runs it outside an image build" "$(grep -c -- '--keep-root-login) KEEP_ROOT_LOGIN=1 ;;' <<< "$srv")|$(grep -c 'is_docker || configure_ssh_access' <<< "$srv")" "1|1"
chk "asks first, straight after its options" "$(grep -A1 '^    done$' <<< "$srv" | sed -n 2p | tr -d ' ')" "confirm_sealed_install"
chk "and reads -y wherever it is typed, handing it on" "$(grep -c -- '-y|--yes|-q|--quiet) consume_global_flag "\$arg"; rest+=("\$arg") ;;' <<< "$srv")" "1"
chk "do_server_setup, which the base image hashes, holds no sshd step" "$(awk '/^do_server_setup\(\) \{/,/^}$/' "$INSTALL" | grep -c -E 'sshd|PermitRootLogin|DenyUsers|derive_ssh_access|confirm_sealed_install')" "0"
site="$(awk '/^do_site_create\(\) \{/,/^}$/' "$INSTALL")"
chk "install.sh site still accepts --beta-root-access, and does nothing with it" "$(grep -c -- '--beta-root-access)' <<< "$site")|$(grep -v '^#' "$INSTALL" | grep -c 'BETA_ROOT_ACCESS')" "1|0"

echo
echo "root_ssh_login gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
