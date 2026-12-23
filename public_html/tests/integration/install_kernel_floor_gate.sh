#!/bin/bash
# @joinery-test
# name: install_kernel_floor
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/install.sh, maintenance_scripts/install_tools/install_parser_jail.sh, maintenance_scripts/install_tools/Dockerfile.base]
#
# The installer's kernel floor. The parser jail's launcher refuses every run
# on a kernel older than Linux 6.12 (Landlock ABI 6), so a site installed
# there answers while no uploaded file is processed. Ubuntu 26.04 running as
# a container on an older host passed the release check with the host's
# kernel (node joinery on getjoinery, 2026-12-13: installed 12-09, noticed by
# the plane four days later).
#
#   - kernel_floor_check: passes 6.12 and later however the release is
#     spelled, refuses anything older or unreadable with the reason and the
#     container case named, and proceeds with a warning under
#     --allow-old-kernel.
#   - server, docker and site ask it before they install anything; site only
#     warns for a site that is already here (a rebase makes one again); the base
#     image build, which runs server on the host's kernel, is passed the flag.
#   - install_parser_jail.sh: a launcher that cannot run prints the launcher's
#     own reason and what follows from it, and still exits 0 (an upgrade on a
#     machine already installed is not stopped by it).

set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$HERE/../../.." && pwd)"
TOOLS="$ROOT_DIR/maintenance_scripts/install_tools"
INSTALL="$TOOLS/install.sh"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed + 1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed + 1)); fi
}

echo "== kernel_floor_check =="
FN="$(awk '/^KERNEL_FLOOR_MAJOR=/,/^}$/' "$INSTALL")"
run() {  # RELEASE ALLOW -> prints "rc|output"
    local out rc
    out="$(INSTALL_KERNEL_RELEASE="$1" bash -c 'print_warning() { echo "[WARN] $1"; }; print_error() { echo "[ERROR] $1"; }; BLUE=""; NC=""; '"$FN"'; kernel_floor_check "$1"' _ "$2" 2>&1)"; rc=$?
    printf '%s|%s' "$rc" "$out"
}
chk "the function is there to test" "$(grep -c '^kernel_floor_check() {' <<< "$FN")" "1"
for ok in 6.12.0 6.12.0-1-generic 6.14.8-2-pve 7.0.0-38-generic 10.1.0 6.100.3; do
    chk "$ok passes, silently" "$(run "$ok" 0)" "0|"
done
for old in 6.8.12-4-pve 6.11.9 5.15.0-91-generic 6.8.0-45-generic 4.19.0; do
    r="$(run "$old" 0)"
    chk "$old is refused" "${r%%|*}" "1"
done
r="$(run 6.8.12-4-pve 0)"
chk "the refusal names the kernel found" "$(grep -c 'Unsupported kernel: 6.8.12-4-pve' <<< "$r")" "1"
chk "and the floor" "$(grep -c 'Linux 6.12 or later' <<< "$r")" "1"
chk "and what breaks" "$(grep -c 'never' <<< "$r")" "1"
chk "and a container on another machine's kernel" "$(grep -c "another machine's" <<< "$r")" "1"
chk "and the way past" "$(grep -c -- '--allow-old-kernel' <<< "$r")" "1"
r="$(run "not-a-release" 0)"
chk "a release that cannot be read is refused" "${r%%|*}" "1"
r="$(run 6.8.12-4-pve 1)"
chk "--allow-old-kernel proceeds" "${r%%|*}" "0"
chk "with a warning that says what may not work" "$(grep -c 'may not be processed' <<< "$r")" "1"
chk "on a new kernel the flag changes nothing" "$(run 7.0.0-38-generic 1)" "0|"

echo "== server and docker ask it first =="
body() { awk -v f="$1" '$0 ~ "^" f "\\(\\) \\{" { on = 1 } on { print } on && /^}$/ { exit }' "$INSTALL"; }
chk "server asks before the server setup" \
    "$(body do_server | awk '/kernel_floor_check "\$ALLOW_OLD_KERNEL" \|\| exit 1/ { k = NR } /do_server_setup "/ { s = NR } END { print (k && s > k) ? "yes" : "no" }')" "yes"
chk "server takes --allow-old-kernel and keeps it from the setup's own flags" \
    "$(body do_server | grep -c -- '--allow-old-kernel) ALLOW_OLD_KERNEL=1 ;;')" "1"
chk "docker asks before either kind of host is set up" \
    "$(body do_docker_install | awk '/kernel_floor_check "\$ALLOW_OLD_KERNEL" \|\| exit 1/ { k = NR } /do_site_engine_host "/ && !e { e = NR } /print_header "Docker Installation"/ { d = NR } END { print (k && e > k && d > k) ? "yes" : "no" }')" "yes"
chk "docker takes --allow-old-kernel" "$(body do_docker_install | grep -c -- '--allow-old-kernel) ALLOW_OLD_KERNEL=1 ;;')" "1"
chk "site asks once its flags are read, before it reads or prompts for anything" \
    "$(body do_site_create | awk '/kernel_floor_check "\$\{ALLOW_OLD_KERNEL:-0\}" \|\| exit 1/ { k = NR } /ADMIN_PASSWORD_STDIN" = true/ && !p { p = NR } END { print (k && p > k) ? "yes" : "no" }')" "yes"
# A site that is already here is being made again (a rebase has removed its
# container and database volume by then): warned, never stopped.
chk "site only warns for a site that is already here, and refuses a new one" \
    "$(body do_site_create | awk '/if site_is_here "\$SITENAME"; then/ { i = NR } /kernel_floor_check 1 \|\| exit 1/ { w = NR } /^    else$/ && i && !e { e = NR } /kernel_floor_check "\$\{ALLOW_OLD_KERNEL:-0\}" \|\| exit 1/ { r = NR } END { print (i && w == i + 1 && e == w + 1 && r == e + 1) ? "yes" : "no" }')" "yes"
HERE_FN="$(awk '/^site_is_here\(\) \{/,/^}$/' "$INSTALL")"
S="$(mktemp -d)"
mkdir -p "$S/state/etc/joinery/sites/contained" "$S/www/bare/public_html" "$S/www/halfmade"
: > "$S/state/etc/joinery/sites/contained/run_spec"
# Nothing is loaded beforehand, as in install.sh when site reaches the check:
# the function loads the run spec helper itself (it once did not, and every
# site on a container host read as new).
here() { JOINERY_SITE_STATE_ROOT="$S/state" SITE_IS_HERE_WEB_ROOT="$S/www" SCRIPT_DIR="$TOOLS" bash -c "$HERE_FN"'; site_is_here "$1" && echo here || echo new' _ "$1" 2>&1; }
if [ "$(id -u)" = "0" ]; then
    echo "  SKIP: site_is_here against a scratch state root (root reads the real one)"
else
    chk "a site with a run spec is here" "$(here contained)" "here"
    chk "a bare-metal site with its folder is here" "$(here bare)" "here"
    chk "a name with neither is new" "$(here fresh)" "new"
    chk "a folder with no public_html is new" "$(here halfmade)" "new"
    chk "no name is new" "$(here "")" "new"
fi
rm -rf "$S"
chk "site takes --allow-old-kernel" "$(body do_site_create | grep -c -- '--allow-old-kernel)$')" "1"
# A build runs on the host's kernel and cannot be handed a flag: the host's
# own command decided, so the base image's install line always carries it.
chk "the base image build runs server with --allow-old-kernel" \
    "$(grep -c '^    /opt/joinery-build/install.sh server --skip-postgres-password --allow-old-kernel && ' "$TOOLS/Dockerfile.base")" "1"
chk "and that is its only run of install.sh server" "$(grep -c 'install.sh server' <(grep -v '^#' "$TOOLS/Dockerfile.base"))" "1"
chk "the server setup the base image build hashes does not carry the check" "$(body do_server_setup | grep -c 'kernel_floor_check')" "0"
chk "the help names the flag" "$(grep -c 'echo "  --allow-old-kernel ' "$INSTALL")" "1"

echo "== install_parser_jail.sh says why a launcher cannot run =="
STEP="$(awk '/^want="\$\(id -u "\$\{JAIL_USER\}"\)"$/,/^fi$/' "$TOOLS/install_parser_jail.sh")"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
step() {  # LAUNCHER_BODY -> the step's output; the jail user is this user
    printf '#!/bin/sh\n%s\n' "$1" > "$T/launcher"; chmod 755 "$T/launcher"
    JAIL_USER="$(id -un)" DEST="$T/launcher" bash -c "$STEP" 2>&1
}
chk "the step is there to test" "$(grep -c 'tail -n 1' <<< "$STEP")" "1"
chk "a run as the jail user is ok" "$(step "id -u" | grep -c '^parser jail: ok - ')" "1"
r="$(step 'echo "joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later" >&2; exit 125')"
chk "a refusal prints the launcher's reason" "$(grep -c 'cannot run here: joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later' <<< "$r")" "1"
chk "and that uploads will not be processed" "$(grep -c 'saved and not processed' <<< "$r")" "1"
chk "and the kernel it needs, and whose it is in a container" "$(grep -c "Linux 6.12 or later; in a container that is the host's kernel" <<< "$r")" "1"
r="$(step 'echo "joinery-jail: user joinery-jail does not exist" >&2; exit 125')"
chk "another refusal has no kernel line" "$(grep -c 'Linux 6.12' <<< "$r")|$(grep -c 'cannot run here: joinery-jail: user' <<< "$r")" "0|1"
chk "a wrong uid is still named as one" "$(step 'echo 1' | grep -c "reported uid '1', expected")" "1"
chk "silence is named" "$(step 'exit 1' | grep -c 'cannot run here: it gave no reason')" "1"

echo
echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
