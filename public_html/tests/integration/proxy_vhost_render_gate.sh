#!/bin/bash
# @joinery-test
# name: proxy_vhost_render
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 240
# covers: [maintenance_scripts/install_tools/render_vhost.sh, maintenance_scripts/install_tools/_vhost_render.sh, maintenance_scripts/install_tools/default_proxy_vhost.conf]
#
# render_vhost.sh --machine: a container host's proxy vhosts are kept in step
# with default_proxy_vhost.conf, as a site keeps its own.
#
#   - a vhost any shipped proxy template rendered is adopted and rendered again
#     for the same site, name and port, the old file kept;
#   - one an operator edited is left as it is, with the new render beside it;
#   - another program's proxy, and a site that is not enabled, are not touched;
#   - a render Apache refuses is put back, its copy removed, and the next site
#     is still done;
#   - Apache is reloaded once however many changed, and not at all when none did;
#   - when Apache stops at that reload the old vhosts come back and it is
#     started, and the render that stopped it is not tried again;
#   - a reload a stopped run still owed is made by the next one;
#   - an edit made in between is never lost, and an Apache that failed is
#     brought back where one somebody stopped is left alone;
#   - two sites' converges at once wait for each other;
#   - a reclaimed vhost that stops Apache goes back to the owner's text;
#   - a machine with a site of its own does its container sites too;
#   - nothing is made under /var/www/html.
#
# apache2ctl and systemctl are stubs, Apache is a sleep whose pid file is in
# this gate's own Apache folder. render_vhost.sh's waits are short here (a
# stand-in sleep): what it waits for has happened by the time a stub returns.
# Only the two converges at once run at the real pace, which is what makes
# them meet.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/install_tools"
SCRIPT="$TOOLS/render_vhost.sh"
T=$(mktemp -d)
trap 'kill "$(cat "$T/apache2/apache2.pid" 2>/dev/null)" 2>/dev/null; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
if [ "$(id -u)" = 0 ]; then
    echo "  FAIL: run without root: root's run always means this machine's own Apache"; exit 1
fi

A="$T/apache2/sites-available"; E="$T/apache2/sites-enabled"
mkdir -p "$A" "$E" "$T/bin"
cat > "$T/bin/apache2ctl" <<STUB
#!/bin/bash
echo "\$*" >> "$T/calls"
[ "\$1" = -t ] && grep -q 'ServerName bad.test' "$A/bad.conf" 2>/dev/null && grep -q '^#Version $(sed -n 's/^#Version //p' "$TOOLS/default_proxy_vhost.conf")' "$A/bad.conf" \
    && { echo "AH00526: line 1: refused here"; exit 1; }
[ "\$1" = -t ] && for _ in \$(seq 100); do [ -f "$T/hold" ] || break; /usr/bin/sleep 0.1; done
poisoned() { [ -s "$T/poison" ] && cat "$E"/*.conf 2>/dev/null | grep -qf "$T/poison"; }
if [ "\$1" = graceful ] && { [ -f "$T/dies" ] || poisoned; }; then
    pid="\$(cat "$T/apache2/apache2.pid")"
    kill "\$pid" 2>/dev/null
    # A killed process is still there for a moment, longer on a busy machine.
    for _ in \$(seq 500); do kill -0 "\$pid" 2>/dev/null || break; /usr/bin/sleep 0.01; done
fi
exit 0
STUB
cat > "$T/bin/systemctl" <<STUB
#!/bin/bash
echo "systemctl \$*" >> "$T/calls"
[ "\$1" = is-failed ] && { [ -f "$T/failed" ]; exit; }
[ "\$1" = start ] && [ -s "$T/poison" ] && cat "$E"/*.conf 2>/dev/null | grep -qf "$T/poison" && exit 1
[ "\$1" = start ] && { /usr/bin/sleep 300 >/dev/null 2>&1 & echo \$! > "$T/apache2/apache2.pid"; }
exit 0
STUB
cat > "$T/bin/sleep" <<STUB
#!/bin/bash
[ -f "$T/real_pace" ] || set -- 0.02
exec /usr/bin/sleep "\$@"
STUB
chmod +x "$T/bin/apache2ctl" "$T/bin/systemctl" "$T/bin/sleep"
export PATH="$T/bin:$PATH" JOINERY_APACHE_ETC="$T/apache2" JOINERY_PLACEHOLDER_ROOT="$T/ph" JOINERY_LETSENCRYPT_DIR="$T/le"

render() { sed -e "s|{{DOMAIN_NAME}}|$3|g" -e "s|{{SITE_NAME}}|$2|g" -e "s|{{SERVER_IP}}|*|g" -e "s|{{PORT}}|$4|g" "$1"; }
site() { render "$1" "$2" "$3" "$4" > "$A/$2.conf"; ln -sfn "../sites-available/$2.conf" "$E/$2.conf"; }
reloads() { grep -c '^graceful$' "$T/calls" 2>/dev/null; }
up() { kill -0 "$(cat "$T/apache2/apache2.pid")" 2>/dev/null && echo up || echo down; }
systemctl start apache2
run() { : > "$T/calls"; bash "$SCRIPT" --machine "$T/bundle" 2>&1; }

echo "=== every shipped proxy template is adopted and brought up to date ==="
port=8100; n=0
for old in "$TOOLS"/vhost_history/default_proxy_vhost-*.conf; do
    n=$((n+1)); port=$((port+1)); site "$old" "old$n" "old$n.test" "$port"
done
site "$TOOLS/default_proxy_vhost.conf" current current.test 8200
site "$TOOLS/vhost_history/default_proxy_vhost-1.05.conf" edited edited.test 8201
sed -i '0,/ServerName edited.test/s//ServerName edited.test\n    ServerAlias other.test/' "$A/edited.conf"
site "$TOOLS/vhost_history/default_proxy_vhost-1.05.conf" bad bad.test 8202
site "$TOOLS/vhost_history/default_proxy_vhost-1.05.conf" off off.test 8203; rm "$E/off.conf"
printf '<VirtualHost *:80>\n    ServerName grafana.test\n    ProxyPass / http://127.0.0.1:3000/\n</VirtualHost>\n' > "$A/grafana.conf"
ln -s ../sites-available/grafana.conf "$E/grafana.conf"
cp -a "$A" "$T/before"
folders_before="$(ls /var/www/html)"
out="$(run)"; rc=$?
port=8100; i=0; wrong=""; kept=""
for old in "$TOOLS"/vhost_history/default_proxy_vhost-*.conf; do
    i=$((i+1)); port=$((port+1))
    render "$TOOLS/default_proxy_vhost.conf" "old$i" "old$i.test" "$port" | cmp -s - "$A/old$i.conf" || wrong+="${old##*/} "
    cat "$A/old$i.conf".before-render.* 2>/dev/null | cmp -s - "$T/before/old$i.conf" || kept+="${old##*/} "
done
chk "each is the current render for its own site, name and port" "$wrong" ""
chk "with the old file kept beside it" "$kept" ""
chk "there were templates to try" "$([ "$n" -ge 8 ] && echo yes || echo "$n")" "yes"
chk "the current one is as it was" "$(cmp -s "$A/current.conf" "$T/before/current.conf" && echo same)" "same"
chk "an operator's edit is left as it is" "$(cmp -s "$A/edited.conf" "$T/before/edited.conf" && echo same)" "same"
chk "  with the new render beside it" "$(render "$TOOLS/default_proxy_vhost.conf" edited edited.test 8201 | cmp -s - "$A/edited.conf.new" && echo there)" "there"
chk "  and told what it goes without" "$(printf '%s\n' "$out" | grep -c 'may be told a wrong address for a visitor')" "1"
chk "a site that is not enabled is left alone" "$(cmp -s "$A/off.conf" "$T/before/off.conf" && echo same)" "same"
chk "another program's proxy is not looked at" "$(cmp -s "$A/grafana.conf" "$T/before/grafana.conf" && echo same):$(printf '%s\n' "$out" | grep -c grafana)" "same:0"
chk "a render Apache refuses is put back" "$(cmp -s "$A/bad.conf" "$T/before/bad.conf" && echo same)" "same"
chk "  and the run says so and fails" "$rc:$(printf '%s\n' "$out" | grep -c 'does not parse; putting the previous one back')" "1:1"
chk "  with no copy of it left behind" "$(ls "$A" | grep -c '^bad.conf.before-render')" "0"
chk "Apache is reloaded once, for all of them" "$(reloads)" "1"
chk "nothing is made under /var/www/html" "$(ls /var/www/html)" "$folders_before"

echo "=== again: nothing changes ==="
rm -f "$A/bad.conf" "$E/bad.conf"
cp -a "$A" "$T/second"
out="$(run)"; rc=$?
chk "exit 0, no reload" "$rc:$(reloads)" "0:0"
chk "and every vhost is as it was" "$(diff -rq "$A" "$T/second")" ""

echo "=== a reload that stops Apache ==="
O="$TOOLS/vhost_history/default_proxy_vhost-1.05.conf"
site "$O" s1 s1.test 8301; site "$O" s2 s2.test 8302; cp "$A/s1.conf" "$T/s1"; cp "$A/s2.conf" "$T/s2"
touch "$T/dies"; out="$(run)"; rc=$?; rm "$T/dies"
chk "the run fails and says so" "$rc:$(printf '%s\n' "$out" | grep -c 'Apache stopped at the reload')" "1:1"
chk "both vhosts are the old ones again" "$(cmp -s "$A/s1.conf" "$T/s1" && cmp -s "$A/s2.conf" "$T/s2" && echo old)" "old"
chk "and Apache was started again" "$(up)" "up"
out="$(run)"; rc=$?
chk "the same render is not tried again" "$rc:$(reloads):$(printf '%s\n' "$out" | grep -c 'It is tried again when the template changes, or when .*refused is removed')" "0:0:2"
NEXT="$T/next"; mkdir -p "$NEXT/maintenance_scripts"; cp -a "$TOOLS" "$NEXT/maintenance_scripts/"
sed -i '1s/$/9/' "$NEXT/maintenance_scripts/install_tools/default_proxy_vhost.conf"
: > "$T/calls"; out="$(bash "$NEXT/maintenance_scripts/install_tools/render_vhost.sh" --machine x 2>&1)"; rc=$?
chk "the next template is" "$rc:$(reloads):$(head -1 "$A/s1.conf")" "0:1:$(head -1 "$NEXT/maintenance_scripts/install_tools/default_proxy_vhost.conf")"

echo "=== a run that stopped before its reload ==="
site "$O" s3 s3.test 8303
bash "$SCRIPT" --proxy s3 >/dev/null 2>&1
chk "one vhost's own run does not touch Apache" "$(grep -c "^$A/s3.conf" "$A/.joinery-unapplied")" "1"
rm -f "$A"/s1.conf "$A"/s2.conf "$E"/s1.conf "$E"/s2.conf
site "$TOOLS/default_proxy_vhost.conf" current current.test 8200
rm -f "$A"/old*.conf "$E"/old*.conf
out="$(run)"
chk "the next run reloads, though it changed nothing" "$(reloads):$([ -e "$A/.joinery-unapplied" ] && echo owed || echo done)" "1:done"

echo "=== a machine with a site of its own ==="
rm -f "$A/edited.conf" "$E/edited.conf"
site "$O" s4 s4.test 8304
OWN_OLD="$TOOLS/vhost_history/default_virtualhost-2.13.conf"
site "$OWN_OLD" ownsite own.test ""; mkdir -p "$T/www/ownsite"
: > "$T/calls"; out="$(bash "$SCRIPT" ownsite "$T/www/ownsite" 2>&1)"; rc=$?
chk "its own vhost is brought up to date" "$(cmp -s <(render "$TOOLS/default_virtualhost.conf" ownsite own.test "") "$A/ownsite.conf" && echo new)" "new"
chk "  with its test site's folders made" "$([ -d "$T/www/ownsite_test/logs" ] && echo made)" "made"
chk "its container sites are rendered too, one reload for all" "$rc:$(reloads):$(cmp -s <(render "$TOOLS/default_proxy_vhost.conf" s4 s4.test 8304) "$A/s4.conf" && echo new)" "0:1:new"

: > "$T/calls"; out="$(bash "$SCRIPT" ownsite "$T/www/ownsite" 2>&1)"; rc=$?
chk "again: nothing said, no reload" "$rc:$(reloads):$out" "0:0:"
sed -i '0,/ServerName own.test/s//ServerName own.test\n        ServerAlias extra.test/' "$A/ownsite.conf"; cp "$A/ownsite.conf" "$T/own"
: > "$T/calls"; out="$(bash "$SCRIPT" ownsite "$T/www/ownsite" 2>&1)"; rc=$?
chk "an operator's edit to it is kept, no reload" "$(cmp -s "$A/ownsite.conf" "$T/own" && echo same):$(reloads)" "same:0"

echo "=== one site ==="
out="$(bash "$SCRIPT" --proxy grafana 2>&1)"; rc=$?
chk "a vhost that is not ours is not rendered over when named" "$(cmp -s "$A/grafana.conf" "$T/before/grafana.conf" && echo same)" "same"
out="$(bash "$SCRIPT" --proxy '../x' 2>&1)"; rc=$?
chk "a name that is not a site's is refused" "$rc" "2"

# A tools tree whose proxy template differs by one line.
tree() { mkdir -p "$T/$1/maintenance_scripts"; cp -a "$TOOLS" "$T/$1/maintenance_scripts/"; echo "$2" >> "$T/$1/maintenance_scripts/install_tools/default_proxy_vhost.conf"; }
with() { local t="$1"; shift; bash "$T/$t/maintenance_scripts/install_tools/render_vhost.sh" "$@" 2>&1; }
fresh() {
    kill "$(cat "$T/apache2/apache2.pid" 2>/dev/null)" 2>/dev/null
    rm -rf "${A:?}" "${E:?}" "$T/apache2/systemd" "$T/failed" "$T/poison"; mkdir -p "$A" "$E"
    systemctl start apache2; : > "$T/calls"
}
owed() { [ -e "$A/.joinery-unapplied" ] && echo owed || echo done; }
tree stops "# stops Apache"; tree noparse "#"
sed -i 's/ServerName {{DOMAIN_NAME}}/ServerName bad.test/' "$T/noparse/maintenance_scripts/install_tools/default_proxy_vhost.conf"

echo "=== a stopped run, then a render that does not parse ==="
fresh; site "$O" s1 s1.test 8301; bash "$SCRIPT" --proxy s1 >/dev/null 2>&1
mv "$T/bin/apache2ctl" "$T/bin/apache2ctl.real"
printf '#!/bin/bash\n[ "$1" = -t ] && grep -q "ServerName bad.test" "%s/s1.conf" && { echo refused; exit 1; }\nexec "%s" "$@"\n' "$A" "$T/bin/apache2ctl.real" > "$T/bin/apache2ctl"; chmod +x "$T/bin/apache2ctl"
with noparse --machine x >/dev/null
mv "$T/bin/apache2ctl.real" "$T/bin/apache2ctl"
chk "the reload the stopped run owed is still made" "$(reloads):$(owed):$(render "$TOOLS/default_proxy_vhost.conf" s1 s1.test 8301 | cmp -s - "$A/s1.conf" && echo stopped-runs-render)" "1:done:stopped-runs-render"

echo "=== two lines for one vhost ==="
fresh; site "$O" s1 s1.test 8301; cp "$A/s1.conf" "$T/s1"
bash "$SCRIPT" --proxy s1 >/dev/null 2>&1; echo "# stops Apache" > "$T/poison"
with stops --machine x >/dev/null
chk "what Apache last ran comes back, and it runs" "$(cmp -s "$A/s1.conf" "$T/s1" && echo old):$(up)" "old:up"
: > "$T/calls"; with stops --machine x >/dev/null
chk "the render that stopped it is not tried a second time" "$(reloads):$(up)" "0:up"

echo "=== an edit made after a stopped run ==="
fresh; site "$O" s1 s1.test 8301; echo "# stops Apache" > "$T/poison"; with stops --proxy s1 >/dev/null
echo "# the operator's line" >> "$A/s1.conf"
with stops --machine x >/dev/null
chk "the edit is kept beside the vhost put back" "$(grep -c "operator's line" "$A/s1.conf"):$(cat "$A"/s1.conf.before-put-back.* | grep -c "operator's line"):$(up)" "0:1:up"

echo "=== Apache down with a render that was never applied ==="
fresh; site "$O" s1 s1.test 8301; cp "$A/s1.conf" "$T/s1"; with stops --proxy s1 >/dev/null
kill "$(cat "$T/apache2/apache2.pid")"; echo "# stops Apache" > "$T/poison"
touch "$T/apache2/supervisor.hold"; with stops --machine x >/dev/null; rm "$T/apache2/supervisor.hold"
chk "one a tool holds down in a container is not started" "$(up):$(owed)" "down:owed"
mkdir "$T/apache2/systemd"; : > "$T/calls"
out="$(with stops --machine x)"
chk "one somebody stopped is not started" "$(up):$(owed):$(printf '%s\n' "$out" | grep -c 'apply when it is started')" "down:owed:1"
touch "$T/failed"; with stops --machine x >/dev/null
chk "one that failed is brought back on the old vhost" "$(up):$(owed):$(cmp -s "$A/s1.conf" "$T/s1" && echo old)" "up:done:old"

echo "=== something else stops Apache ==="
fresh; site "$O" s1 s1.test 8301; printf '# another program\n' > "$A/other.conf"; ln -s ../sites-available/other.conf "$E/other.conf"
echo "# another program" > "$T/poison"
for n in 1 2; do
    out="$(run)"; rc=$?
    chk "run $n says Apache is not running and blames no render" "$rc:$(printf '%s\n' "$out" | grep -c 'Apache is NOT running'):$(ls -a "$A" | grep -c refused):$(owed)" "1:1:0:owed"
done
rm "$A/other.conf" "$E/other.conf"; run >/dev/null
chk "once that is gone the next run starts it, on the new vhost" "$(up):$(owed):$(head -1 "$A/s1.conf")" "up:done:$(head -1 "$TOOLS/default_proxy_vhost.conf")"

echo "=== two sites' converges at once ==="
fresh; site "$O" s1 s1.test 8301; site "$O" s2 s2.test 8302; rm "$E/s2.conf"; touch "$T/real_pace"
bash "$SCRIPT" --machine x > "$T/one" 2>&1 &
for _ in $(seq 100); do [ "$(reloads)" = 1 ] && break; sleep 0.1; done
ln -s ../sites-available/s2.conf "$E/s2.conf"
# The second is held just after it wrote its vhost, until the first is done.
one=$!; touch "$T/hold"; bash "$SCRIPT" --machine x > "$T/two" 2>&1 & two=$!
wait "$one"; rm "$T/hold"; wait "$two"; rc=$?; rm "$T/real_pace"
chk "each applies its own vhost, one after the other" "$rc:$(grep -c 'reloaded Apache' "$T/one"):$(grep -c 'reloaded Apache' "$T/two"):$(reloads):$(owed)" "0:1:1:2:done"

echo "=== a reclaimed vhost that stops Apache ==="
fresh; mkdir -p "$T/reclaimed" "$T/www/s1"; export JOINERY_RECLAIM_DIR="$T/reclaimed"
site "$TOOLS/default_proxy_vhost.conf" s1 s1.test 8301; sed -i '0,/ServerName s1.test/s//ServerName s1.test\n    ServerAlias extra.test/' "$A/s1.conf"; cp "$A/s1.conf" "$T/s1"
echo "# stops Apache" > "$T/poison"
for n in 1 2; do
    mv "$A/s1.conf" "$T/reclaimed/copy$n"; echo "$T/reclaimed/copy$n" > "$T/reclaimed/vhost-pending.s1"
    : > "$T/calls"; with stops s1 "$T/www/s1" >/dev/null; rc=$?
    chk "reclaim $n: the owner's text is back, and Apache is tried once in all" "$rc:$(cmp -s "$A/s1.conf" "$T/s1" && echo back):$(reloads):$(up)" "1:back:$((2-n)):up"
done
rm -f "$T/reclaimed"/vhost-pending.*; bash "$SCRIPT" s1 "$T/www/s1" >/dev/null 2>&1
chk "and it is still the operator's to a later converge" "$(cmp -s "$A/s1.conf" "$T/s1" && echo same)" "same"

echo
if [ "$failed" = 0 ]; then echo "RESULT: PASS $passed 0"; exit 0; fi
echo "RESULT: FAIL $passed $failed"; exit 1
