#!/bin/bash
# @joinery-test
# name: disk_usage
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 600
# covers: [maintenance_scripts/sysadmin_tools/disk_usage.sh]
#
# disk_usage.sh is what the agent's disk_usage observe word runs as root
# (specs/disk_headroom_and_unit_diagnosis.md § 11). This gate pins its
# contract (and specs/agent_disk_diagnosis.md WP2, WP3): it takes nothing, an argument changes nothing, the object always
# has every key, every entry is a path and a byte count and never a file, the
# lists are capped here, du never leaves the filesystem it started on, and
# nothing writes.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/disk_usage.sh"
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

jv() {
    php -r '
        $o = json_decode(file_get_contents($argv[1]), true);
        if (!is_array($o)) { echo "NOTJSON"; exit; }
        $path = $argv[2]; $v = $o;
        if ($path !== "") { foreach (explode(".", $path) as $k) { if (!is_array($v) || !array_key_exists($k, $v)) { echo "ABSENT"; exit; } $v = $v[$k]; } }
        if ($argv[3] === "type") { echo is_array($v) ? (array_is_list($v) ? "list" : "object") : gettype($v); exit; }
        if ($argv[3] === "count") { echo is_array($v) ? count($v) : "NOTLIST"; exit; }
        if ($argv[3] === "keys") { echo is_array($v) ? implode(",", array_keys($v)) : "NOTOBJ"; exit; }
        echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : json_encode($v));
    ' "$1" "$2" "${3:-value}"
}

KEYS="filesystem,tree,data_root,machine,var_lib_other_bytes,depth,max_entries,generated_at"
MACHINE="/var/log,/var/lib/postgresql,/var/cache,/var/backups,/var/lib/docker,/var/lib/containers,/var/lib/containerd,/var/lib/joinery,/var/lib/joinery-jail,/var/lib/joinery-package-fixes-build,/var/lib/joinery-site-engine-build,/var/lib/snapd,/var/lib/apt,/var/lib/dpkg,/var/lib/rspamd,/usr,/boot,/var/lib,/var/www,/var/spool,/var/tmp,/root,/home,/opt,/srv,/snap"

echo "=== A whole run, over sample folders ==="
# The script on a small site tree of its own, with the real du. For a folder
# of the machine itself du is given a small sample instead: walking this
# machine's whole disk takes a minute or more and proves nothing further.
SITE="$T/box/site"
mkdir -p "$SITE/public_html/uploads" "$SITE/backups/old" "$SITE/maintenance_scripts/sysadmin_tools" "$T/small"
head -c 3000000 /dev/zero > "$SITE/backups/old/a"; head -c 1000000 /dev/zero > "$SITE/public_html/uploads/b"
cp "$SCRIPT" "$SITE/maintenance_scripts/sysadmin_tools/"
cat > "$T/small/du" <<STUB
#!/bin/bash
set -o pipefail
t="\${@: -1}"
case "\$t" in "$T"/*) exec /usr/bin/du "\$@" ;; esac
mkdir -p "$T/sample\$t"; head -c 5000 /dev/zero > "$T/sample\$t/file"
/usr/bin/du "\${@:1:\$#-1}" "$T/sample\$t" | sed "s|\t$T/sample|\t|"
STUB
chmod +x "$T/small/du"
whole() { PATH="$T/small:$PATH" bash "$SITE/maintenance_scripts/sysadmin_tools/disk_usage.sh" "$@"; }
whole > "$T/real.json" 2> "$T/real.err"; rc=$?
chk "exit 0" "$rc" "0"
chk "one line" "$(wc -l < "$T/real.json")" "1"
chk "nothing on stderr" "$(wc -c < "$T/real.err")" "0"
chk "a JSON object" "$(jv "$T/real.json" "" type)" "object"
chk "every key present, in order" "$(jv "$T/real.json" "" keys)" "$KEYS"
chk "the filesystem is this site's web root" "$(jv "$T/real.json" filesystem.path)" "$SITE/public_html"
chk "the filesystem figures are integers" "$(jv "$T/real.json" filesystem.used_bytes type)/$(jv "$T/real.json" filesystem.avail_bytes type)" "integer/integer"
chk "the tree is this site root" "$(jv "$T/real.json" tree.path)" "$SITE"
chk "the tree total is what du says it is" "$(jv "$T/real.json" tree.total_bytes type)/$(jv "$T/real.json" tree.total_bytes)" "integer/$(/usr/bin/du -x -b -s "$SITE" | cut -f1)"
chk "a walk that read everything says so" "$(jv "$T/real.json" tree.partial type)/$(jv "$T/real.json" tree.partial)" "boolean/false"
chk "the tree entries are a list" "$(jv "$T/real.json" tree.entries type)" "list"
chk "two levels of it, the folder with the most first" "$(jv "$T/real.json" tree.entries.0.path)/$(jv "$T/real.json" tree.entries.0.bytes)/$(grep -c '"backups/old"' "$T/real.json")" "backups/$(/usr/bin/du -b -s "$SITE/backups" | cut -f1)/1"
chk "at most twenty of them" "$( [ "$(jv "$T/real.json" tree.entries count)" -le 20 ]; echo $? )" "0"
chk "the depth and cap are reported" "$(jv "$T/real.json" depth)/$(jv "$T/real.json" max_entries)" "2/20"
if findmnt -n --mountpoint /srv/joinery >/dev/null 2>&1; then
    chk "this host's data root is reported" "$(jv "$T/real.json" data_root.tree.path)" "/srv/joinery"
    chk "its image is the compiled file with an integer, or none" "$( i=$(jv "$T/real.json" data_root.image); [ "$i" = "none" ] || { [ "$(jv "$T/real.json" data_root.image keys)" = "path,allocated_bytes" ] && [ "$(jv "$T/real.json" data_root.image.path)" = "/srv/joinery.img" ] && [ "$(jv "$T/real.json" data_root.image.allocated_bytes type)" = "integer" ]; }; echo $? )" "0"
else
    chk "a host with no data root says none" "$(jv "$T/real.json" data_root)" "none"
fi
chk "generated_at is now" "$( g=$(jv "$T/real.json" generated_at); n=$(date -u +%s); [ "$g" -le "$n" ] && [ "$g" -ge $((n-300)) ]; echo $? )" "0"

echo "=== Every entry is a directory and a size, and nothing else ==="
php -r '
    $o = json_decode(file_get_contents($argv[1]), true);
    $bad = 0;
    foreach (array_merge($o["tree"]["entries"], $o["machine"]) as $e) {
        if (array_keys($e) !== ["path", "bytes"]) { $bad++; continue; }
        if (!is_string($e["path"]) || $e["path"] === "") { $bad++; }
        if (!is_int($e["bytes"]) && $e["bytes"] !== "absent") { $bad++; }
    }
    echo $bad;
' "$T/real.json" > "$T/shape"
chk "no entry carries anything but a path and a byte count" "$(cat "$T/shape")" "0"
chk "biggest first" "$( php -r '
    $e = json_decode(file_get_contents($argv[1]), true)["tree"]["entries"];
    $last = PHP_INT_MAX;
    foreach ($e as $x) { if ($x["bytes"] > $last) { echo 1; exit; } $last = $x["bytes"]; }
    echo 0;
' "$T/real.json" )" "0"
chk "the machine list is the compiled one" "$( php -r '
    $m = json_decode(file_get_contents($argv[1]), true)["machine"];
    echo implode(",", array_column($m, "path"));
' "$T/real.json" )" "$MACHINE"
chk "what /var/lib holds outside the named folders is one figure" "$( t=$(jv "$T/real.json" var_lib_other_bytes type); v=$(jv "$T/real.json" var_lib_other_bytes); [ "$t" = "integer" ] || [ "$v" = "unknown" ] || [ "$v" = "absent" ]; echo $? )" "0"

echo "=== An argument and stdin change nothing ==="
# With a folder in the tree that cannot be read, too (root reads every one).
mkdir "$SITE/locked"; chmod 000 "$SITE/locked"
echo "some stdin the script must ignore" | whole / --max-depth=9 /etc > "$T/arg.json" 2> "$T/arg.err"; rc=$?
chmod 700 "$SITE/locked"
chk "a walk that could not read everything says so, and still answers" "$rc/$(jv "$T/arg.json" tree.partial)/$(jv "$T/arg.json" tree.total_bytes type)/$(wc -c < "$T/arg.err")" "0/$([ "$(id -u)" = 0 ] && echo false || echo true)/integer/0"
chk "with arguments and stdin: the same keys" "$(jv "$T/arg.json" "" keys)" "$KEYS"
chk "the argument did not become the tree" "$(jv "$T/arg.json" tree.path)" "$SITE"
chk "the argument did not become the depth" "$(jv "$T/arg.json" depth)" "2"
chk "no environment hook: the script reads none" "$(grep -c 'JOINERY_' "$SCRIPT")" "0"

echo "=== The caps are the script's, against a stubbed du ==="
mkdir -p "$T/bin"
cat > "$T/bin/du" <<STUB
#!/bin/bash
# The walked root's own line, then more directories than the cap allows, in
# an order that is not the reported one.
r="\${@: -1}"
echo -e "999999999\t\$r"
for i in \$(seq 1 40); do echo -e "\$((i * 1000))\t\$r/dir\$i"; done
echo -e "5\t\$r/weird\"name\\\$(reboot)"
STUB
chmod +x "$T/bin/du" 2>/dev/null || true
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/stub.json" 2>/dev/null
chk "stubbed run: still a JSON object" "$(jv "$T/stub.json" "" type)" "object"
chk "capped at twenty entries" "$(jv "$T/stub.json" tree.entries count)" "20"
chk "the biggest is first" "$(jv "$T/stub.json" tree.entries.0.path)/$(jv "$T/stub.json" tree.entries.0.bytes)" "dir40/40000"
chk "the site root's own line became the total, not an entry" "$(jv "$T/stub.json" tree.total_bytes)" "999999999"
chk "paths are relative to the tree" "$(jv "$T/stub.json" tree.entries.1.path)" "dir39"
chk "a hostile directory name cannot break the JSON" "$(jv "$T/stub.json" "" type)" "object"

echo "=== The data root, where one is mounted (one_data_root WP2) ==="
printf '#!/bin/bash\ncase "$*" in *"--mountpoint /srv/joinery") echo /srv/joinery ;; *) exit 1 ;; esac\n' > "$T/bin/findmnt"
chmod +x "$T/bin/findmnt"
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/dr.json" 2>/dev/null
chk "every key present" "$(jv "$T/dr.json" "" keys)" "$KEYS"
chk "the data root: its figures, its tree, its image, its depth" "$(jv "$T/dr.json" data_root keys)" "filesystem,tree,image,depth"
chk "walked from its own top, to depth three" \
    "$(jv "$T/dr.json" data_root.filesystem.path)|$(jv "$T/dr.json" data_root.tree.path)|$(jv "$T/dr.json" data_root.depth)" "/srv/joinery|/srv/joinery|3"
chk "its own line is its total, and its entries are capped and relative" \
    "$(jv "$T/dr.json" data_root.tree.total_bytes)|$(jv "$T/dr.json" data_root.tree.entries count)|$(jv "$T/dr.json" data_root.tree.entries.0.path)" "999999999|20|dir40"
chk "the site tree is still the site root's" "$(jv "$T/dr.json" tree.path)" "$ROOT"

echo "=== The data root's image (agent_disk_diagnosis WP2) ==="
# No loop device on the compiled file: no image, whatever else backs the data root.
printf '#!/bin/bash\nexit 0\n' > "$T/bin/losetup"; chmod +x "$T/bin/losetup"
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/noimg.json" 2>/dev/null
chk "a data root no loop device backs from the compiled file has no image" "$(jv "$T/noimg.json" data_root.image)" "none"
# A loop device on it: the file's held blocks, under the compiled path only.
printf '#!/bin/bash\n[ "$*" = "-n -O NAME -j /srv/joinery.img" ] && echo /dev/loop9\nexit 0\n' > "$T/bin/losetup"
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/img.json" 2>/dev/null
chk "a file-backed data root reports the compiled path and what it holds" \
    "$(jv "$T/img.json" data_root.image.path)|$(jv "$T/img.json" data_root.image.allocated_bytes)" "/srv/joinery.img|999999999"
chk "the image is asked about by the compiled path, never one a device names" "$(grep -c '^DATA_ROOT_IMAGE=/srv/joinery.img$' "$SCRIPT")|$(grep -c 'losetup -n -O NAME -j "\$DATA_ROOT_IMAGE"' "$SCRIPT")|$(grep -c 'losetup' "$SCRIPT" | awk '{print ($1 >= 1)}')" "1|1|1"

echo "=== /var/lib by compiled names and one remainder (agent_disk_diagnosis WP3) ==="
# Per-path figures: /var/lib is 1000000, each named folder under it 10, and one
# of them is a mount point, so it is not in /var/lib's own total.
cat > "$T/bin/du" <<'STUB'
#!/bin/bash
r="${@: -1}"
case "$r" in
    /var/lib) echo -e "1000000\t$r" ;;
    /var/lib/*) echo -e "10\t$r" ;;
    *) echo -e "5\t$r" ;;
esac
STUB
printf '#!/bin/bash\ncase "$*" in *"--mountpoint /var/lib/postgresql") echo /var/lib/postgresql ;; *) exit 1 ;; esac\n' > "$T/bin/findmnt"
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/vl.json" 2>/dev/null
want=1000000
for d in ${MACHINE//,/ }; do
    case "$d" in /var/lib/postgresql) ;; /var/lib/*) [ -d "$d" ] && want=$((want - 10)) ;; esac
done
if [ -d /var/lib ]; then
    chk "the remainder is /var/lib less each named folder on its own disk" "$(jv "$T/vl.json" var_lib_other_bytes)" "$want"
else
    chk "no /var/lib: absent" "$(jv "$T/vl.json" var_lib_other_bytes)" "absent"
fi
chk "the machine list is still only the compiled names" "$( php -r 'echo implode(",", array_column(json_decode(file_get_contents($argv[1]), true)["machine"], "path"));' "$T/vl.json" )" "$MACHINE"
# A figure that could not be read makes the remainder unknown, never a guess.
cat > "$T/bin/du" <<'STUB'
#!/bin/bash
r="${@: -1}"
case "$r" in /var/lib/apt) exit 1 ;; /var/lib) echo -e "1000000\t$r" ;; *) echo -e "10\t$r" ;; esac
STUB
PATH="$T/bin:$PATH" bash "$SCRIPT" > "$T/vu.json" 2>/dev/null
if [ -d /var/lib/apt ]; then
    chk "a named folder that could not be read makes the remainder unknown" "$(jv "$T/vu.json" var_lib_other_bytes)" "unknown"
fi
chk "no folder is opened one level to find names: depth is only the two trees'" "$(grep -c 'emit_tree "' "$SCRIPT")" "2"
chk "the folders people leave things in stay one figure each" "$( php -r '
    $m = array_column(json_decode(file_get_contents($argv[1]), true)["machine"], "path");
    $bad = 0;
    foreach ($m as $p) { foreach (array("/home/", "/root/", "/opt/", "/srv/", "/var/www/", "/var/tmp/") as $pre) { if (strpos($p, $pre) === 0) { $bad++; } } }
    echo $bad;
' "$T/real.json" )" "0"

echo "=== Static pins ==="
# Every line that RUNS du (a timeout line) runs it with -x. Matched on the
# invocation rather than the word, so a sentence in a comment neither passes
# nor fails this.
chk "du never leaves the filesystem (-x, every invocation)" "$( a=$(grep -c 'timeout "\$limit" "\${nice_cmd\[@\]}" du -x -[bB]' "$SCRIPT"); b=$(grep -c '\bdu -' "$SCRIPT"); [ "$a" = "$b" ] && [ "$a" = "3" ]; echo $? )" "0"
chk "du runs under a timeout" "$(grep -c 'timeout "\$limit"' "$SCRIPT")" "3"
chk "one walk's limit and the budget for all of them, under the agent's five minutes" \
    "$(grep -c '^DU_TIMEOUT=240 ' "$SCRIPT")|$(grep -c '^WALK_BUDGET=250$' "$SCRIPT")|$(grep -c 'limit=\$((WALK_BUDGET - SECONDS))' "$SCRIPT")" "1|1|1"
# A spent budget: every figure is unknown and the object still closes, with
# every key. WALK_BUDGET is compiled, so the test runs a copy with it at zero.
mkdir -p "$T/site/maintenance_scripts/sysadmin_tools"
sed 's/^WALK_BUDGET=250$/WALK_BUDGET=0/' "$SCRIPT" > "$T/site/maintenance_scripts/sysadmin_tools/disk_usage.sh"
bash "$T/site/maintenance_scripts/sysadmin_tools/disk_usage.sh" > "$T/spent.json" 2>/dev/null; rc=$?
chk "a spent budget still answers: exit 0, every key" "$rc|$(jv "$T/spent.json" "" keys)" "0|$KEYS"
chk "and what was not walked is unknown, never a number" "$(jv "$T/spent.json" tree.total_bytes)|$(jv "$T/spent.json" tree.partial)|$( php -r '
    $m = json_decode(file_get_contents($argv[1]), true)["machine"]; $n = 0;
    foreach ($m as $e) { if (is_int($e["bytes"])) { $n++; } }
    echo $n;
' "$T/spent.json" )" "unknown|true|0"
chk "du runs politely" "$(grep -c 'nice -n 19' "$SCRIPT")" "2"
chk "the entry cap is 20" "$(grep -c '^MAX_ENTRIES=20' "$SCRIPT")" "1"
chk "the depth is 2" "$(grep -c '^TREE_DEPTH=2' "$SCRIPT")" "1"
chk "the data root is the one other place walked, compiled in, at depth 3" \
    "$(grep -c '^DATA_ROOT=/srv/joinery$' "$SCRIPT")|$(grep -c '^DATA_ROOT_DEPTH=3$' "$SCRIPT")" "1|1"
chk "no file is ever listed: no find, no ls, no stat" "$(grep -c -E '\bfind |\bls |\bstat ' "$SCRIPT")" "0"
chk "nothing writes: no tee, no redirect into /etc or /var, no rm, no mv" "$(grep -c -E '\btee\b|> */(etc|var)|\brm |\bmv |\bcp ' "$SCRIPT")" "0"
chk "exit 0 is the last thing it does" "$(tail -n 1 "$SCRIPT")" "exit 0"

echo
echo "disk_usage gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
