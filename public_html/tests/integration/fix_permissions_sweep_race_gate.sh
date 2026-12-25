#!/bin/bash
# @joinery-test
# name: fix_permissions_sweep_race
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/fix_permissions.sh, maintenance_scripts/install_tools/_own_entry.pl]
#
# fix_permissions.sh walks the site tree under set -e, and a test fixture's
# directory can be removed while it walks. findutils 4.9's -ignore_readdir_race
# does not cover a directory that vanishes between being listed and being
# opened, so the sweep ended with a false "the tree may still be writable"
# alarm. Its sweeps go through own_sweep, which tolerates "No such file or
# directory" for a path strictly under a sweep root and nothing else, and hands
# what find picked to _own_entry.pl, which changes no entry through a link: the
# folders are the web user's, who can swap one in while the walk runs.
#
# This gate lifts own_sweep and own_one out of the script and runs them on a
# scratch tree, as this account; it never runs the script itself.
# FIX_PERMISSIONS_SCRIPT names another copy.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="${FIX_PERMISSIONS_SCRIPT:-$ROOT/maintenance_scripts/install_tools/fix_permissions.sh}"
T=$(mktemp -d)
trap 'chmod -R u+rwx "$T" 2>/dev/null; rm -rf "${T:?}"' EXIT
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

sed -n '/^own_sweep() {$/,/^}$/p; /^own_one() {$/,/^}$/p' "$SCRIPT" > "$T/lib.sh"
chk "the script defines own_sweep and own_one" "$(grep -cE '^own_(sweep|one)\(\) \{$' "$T/lib.sh")" "2"
OWN_ENTRY="$(dirname "$SCRIPT")/_own_entry.pl"
YELLOW=''; NC=''
# shellcheck source=/dev/null
. "$T/lib.sh"
ME="$(id -un):$(id -gn)"

tree() {
    rm -rf "${T:?}/site"
    for i in $(seq 1 20); do mkdir -p "$T/site/zz/d$i/inner"; touch "$T/site/zz/d$i/f"; done
}
# On the first file inside zz/dN, remove every other zz/d* directory: they were
# listed with zz and are gone before find opens them.
VANISH='case "$1" in */zz/d*/f) for x in '"${T:?}"'/site/zz/d*; do [ "$x" = "${1%/f}" ] || rm -rf "${x:?}"; done ;; esac'

echo "=== What the sweep tolerates ==="
tree
own_sweep 750 "$ME" "$T/site" -ignore_readdir_race \( -type f -o -type d \) -exec sh -c "$VANISH" _ {} \; 2>"$T/err"
chk "a directory removed mid-walk does not fail the sweep" "$?" "0"
chk "and says nothing about it" "$(wc -c < "$T/err")" "0"

tree; touch "$T/site/gone"
own_sweep 600 "$ME" "$T/site" -ignore_readdir_race -type f -name gone -exec rm -f {} \; 2>"$T/err"
chk "a file removed before its turn does not fail the sweep, and nothing is said" "$?|$(wc -c < "$T/err")" "0|0"

tree
own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f
chk "a clean walk passes, every file changed and no folder" \
    "$?|$(find "$T/site" -type f -not -perm 640 | wc -l)|$(find "$T/site" -type d -perm 640 | wc -l)" "0|0|0"
touch "$T/site/a 'quoted'
name"
own_sweep 604 "$ME" "$T/site" -ignore_readdir_race -name 'a *'
chk "a name with a quote and a line break is one name" "$?|$(find "$T/site" -perm 604 | wc -l)" "0|2"

# find writes a message in pieces, and _own_entry.pl may speak in the middle of one.
KEEP="$OWN_ENTRY"; OWN_ENTRY="$T/speaks.pl"
echo 'select undef, undef, undef, 0.2; print STDERR "_own_entry.pl: cannot open it\n"; 1 while <STDIN>;' > "$OWN_ENTRY"
( find() { printf 'find: ' >&2; sleep 0.5; printf "'%s': No such file or directory\n" "$T/site/x" >&2; return 1; }
  own_sweep 640 "$ME" "$T/site" -type f 2>"$T/err" )
chk "a message of the one inside a message of the other is still told apart" "$?|$(grep -c 'cannot open it' "$T/err")" "0|1"
OWN_ENTRY="$KEEP"

# A folder swapped for a file or a link between being listed and being opened.
for WHY in 'Not a directory' 'Too many levels of symbolic links'; do
    find() { command find "$@"; echo "find: '$T/site/zz/d1': $WHY" >&2; return 1; }
    tree; own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f 2>"$T/err"
    chk "a folder that is one no longer ($WHY) does not fail it, and the rest is changed" \
        "$?|$(command find "$T/site" -type f -not -perm 640 | wc -l)" "0|0"
    find() { command find "$@"; echo "find: '$T/site': $WHY" >&2; return 1; }
    own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f 2>/dev/null
    chk "a root that is no folder ($WHY) does" "$?" "1"
    unset -f find
done

echo "=== What still fails it ==="
own_sweep 640 "$ME" "$T/no-such-root" -ignore_readdir_race -type f 2>/dev/null
chk "a missing root fails: the sweep is pointed somewhere wrong" "$([ $? -ne 0 ] && echo failed)" "failed"

tree
KEEP="$OWN_ENTRY"; OWN_ENTRY="$T/silent.pl"; echo 'exit 1' > "$OWN_ENTRY"
own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f 2>/dev/null
chk "a change that fails with no message fails" "$([ $? -ne 0 ] && echo failed)" "failed"
OWN_ENTRY="$T/none.pl"
own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f 2>"$T/err"
chk "and so does a tool that is not there" "$([ $? -ne 0 ] && [ -s "$T/err" ] && echo said)" "said"
OWN_ENTRY="$KEEP"

if [ "$(id -u)" -ne 0 ]; then
    tree; mkdir -p "$T/site/locked/sub"; chmod 000 "$T/site/locked"
    own_sweep 700 "$ME" "$T/site" -ignore_readdir_race -type d -name sub 2>"$T/err"
    chk "an unreadable directory fails" "$([ $? -ne 0 ] && echo failed)" "failed"
    chk "and its message is shown" "$(grep -c 'Permission denied' "$T/err")" "1"
    chmod 755 "$T/site/locked"

    tree
    own_sweep 640 root:root "$T/site" -ignore_readdir_race -type f -name f 2>"$T/err"
    chk "an owner it may not set fails" "$([ $? -ne 0 ] && echo failed)" "failed"
    chk "and says which file" "$(grep -c "cannot change the owner of '$T/site/zz/d1/f'" "$T/err")" "1"
else
    echo "  SKIP: the permission checks need a non-root account"
fi

echo "=== No change goes through a link ==="
# What the walk found, and what is there when its turn comes: the swap between.
outside() { rm -rf "${T:?}/outside"; mkdir -p "$T/outside/d"; echo secret > "$T/outside/s"; echo secret > "$T/outside/d/f"; chmod 600 "$T/outside/s" "$T/outside/d/f"; chmod 700 "$T/outside/d"; }
modes() { stat -c %a "$T/outside/s" "$T/outside/d" "$T/outside/d/f" | tr '\n' ' '; }
swap() { rm -rf "${T:?}/site/zz/d1" "${T:?}/site/zz/d2/f"; ln -s "$T/outside/d" "$T/site/zz/d1"; ln -s "$T/outside/s" "$T/site/zz/d2/f"; }
tree; outside
find "$T/site" \( -type f -o -type d \) -printf '%H\0%P\0' > "$T/list"; swap
perl "$OWN_ENTRY" 777 "$ME" < "$T/list"
chk "a file and a folder swapped for links after the walk: what they name is untouched, the rest is changed" \
    "$?|$(modes)|$(stat -c %a "$T/site/zz/d3/f")" "0|600 700 600 |777"
tree; outside; find "$T/site" \( -type f -o -type d \) -print0 > "$T/list"; swap
xargs -0 chmod 777 < "$T/list" 2>/dev/null
chk "the same swap under a chmod by path changes all three (this test can see it)" "$(modes)" "777 777 777 "
outside
printf '%s\0' "$T/site" "../outside/s" | perl "$OWN_ENTRY" 777 "$ME" 2>/dev/null
chk "a path that climbs out of its root is refused" "$([ $? -ne 0 ] && echo refused)|$(modes)" "refused|600 700 600 "
ln -s "$T/outside" "$T/site/rootlink"
printf '%s\0' "$T/site/rootlink" "s" | perl "$OWN_ENTRY" 777 "$ME"
chk "a root that is a link is not entered" "$(modes)" "600 700 600 "
ln -s "$T/outside/s" "$T/site/key"
chk "own_one leaves a link as it is and says so" "$(own_one "$T/site/key" 777 "$ME" pin | grep -c 'is a link; what it names was not changed')|$(modes)" "1|600 700 600 "
echo k > "$T/site/plain"; chmod 666 "$T/site/plain"
own_one "$T/site/plain" 640 "$ME" pin > "$T/said"
chk "and sets a plain file" "$(stat -c %a "$T/site/plain")|$(grep -c "Pinning $T/site/plain to 640" "$T/said")" "640|1"
own_one "$T/site/none" 640 "$ME" pin
chk "a file that is not there is nothing to do" "$?" "0"

echo "=== A file its owner holds (fcntl F_SETLEASE) ==="
# F_SETLEASE is 1024, F_WRLCK is 1; the kernel tells the holder with SIGIO.
cat > "$T/lease.pl" <<'PL'
$SIG{IO} = 'IGNORE';
open my $held, '<', $ARGV[0] or die; fcntl $held, 1024, 1 or die "no lease: $!\n";
open my $said, '>', $ARGV[1]; print $said 1; close $said; sleep 20;
PL
OTHER=root:root; [ "$(id -u)" -ne 0 ] || OTHER=nobody:nogroup
tree; HELD="$T/site/zz/d1/f"; chmod 600 "$HELD"
perl "$T/lease.pl" "$HELD" "$T/leased" 2>"$T/err" & LEASE_PID=$!
for _ in $(seq 1 100); do [ -s "$T/leased" ] && break; sleep 0.02; done
if [ -s "$T/leased" ]; then
    own_sweep 640 "$ME" "$T/site" -ignore_readdir_race -type f 2>"$T/err"
    chk "one that stays its owner's is named and passed over, and the rest is changed" \
        "$?|$(grep -c "cannot open '$HELD'" "$T/err")|$(stat -c %a "$HELD")|$(find "$T/site" -type f -not -perm 640 | wc -l)" "0|1|600|1"
    # As VANISH, but the folder of the file that is held stays.
    own_sweep 604 "$ME" "$T/site" -ignore_readdir_race -type f \
        -exec sh -c 'for x in "$2"/zz/d*; do case "$x" in */d1|"${1%/f}") ;; *) rm -rf "${x:?}" ;; esac; done' _ {} "$T/site" \; 2>"$T/err"
    chk "also in a walk that lost folders on the way" "$?|$(grep -c "cannot open '$HELD'" "$T/err")|$([ -d "$T/site/zz/d9" ] && [ -d "$T/site/zz/d8" ] && echo all there)" "0|1|"
    printf '%s\0' "$T/site" "${HELD#"$T/site/"}" | perl "$OWN_ENTRY" 640 "$OTHER" 2>"$T/err"
    chk "one that is to be taken from its owner still fails, named" "$?|$(grep -c "cannot open '$HELD'" "$T/err")" "1|1"
else
    echo "  SKIP: this filesystem gives no leases ($(cat "$T/err"))"
fi
kill "$LEASE_PID" 2>/dev/null; wait "$LEASE_PID" 2>/dev/null

echo "=== What it sets ==="
G=$(id -Gn | tr ' ' '\n' | grep -vxF "$(id -gn)" | head -1)
tree; chmod 2700 "$T/site/zz/d1"; chmod 4755 "$T/site/zz/d1/f"
own_sweep 770 "$ME" "$T/site" -ignore_readdir_race \( -type f -o -type d \)
chk "a folder keeps its setgid bit, a file loses its setuid bit" "$(stat -c %a "$T/site/zz/d1" "$T/site/zz/d1/f" | tr '\n' ' ')" "2770 770 "
before="$(find "$T/site" -printf '%p %C@\n' | sort | sha256sum)"; sleep 0.05
own_sweep 770 "$ME" "$T/site" -ignore_readdir_race \( -type f -o -type d \)
chk "what is right already is not touched (its change time stays)" "$(find "$T/site" -printf '%p %C@\n' | sort | sha256sum)" "$before"
if [ -n "$G" ]; then
    own_sweep 770 "$(id -un):$G" "$T/site" -ignore_readdir_race -type f
    chk "the group is set" "$(find "$T/site" -type f -not -group "$G" | wc -l)|$(find "$T/site" -type d -group "$G" | wc -l)" "0|0"
fi

echo "=== Every change goes through it ==="
chk "no chown, and no chmod or find of its own but the temporary owner record's" \
    "$(grep -E '^\s*(chown|chmod|find) |-exec ' "$SCRIPT" | grep -v '^#' | sed 's/^ *//' | tr '\n' ';')" 'chmod 644 "$OWNER_NEW";'
chk "five tree sweeps, each with -ignore_readdir_race after its roots" \
    "$(grep -cE '^\s+own_sweep [0-7]+ \S+ "(\$\{EXEC_ROOTS\[@\]\}|\$\{DATA_ROOTS\[@\]\}|\$CONFIG_DIR)" -ignore_readdir_race ' "$SCRIPT")" "5"

echo ""
echo "fix_permissions_sweep_race: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
