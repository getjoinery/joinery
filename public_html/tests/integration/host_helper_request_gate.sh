#!/bin/bash
# @joinery-test
# name: host_helper_request
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 180
# covers: [maintenance_scripts/install_tools/_plugin_installers_start.sh]
#
# A plugin's root helper asked for through root's request queue
# (specs/php_service_sandbox.md D3), from the runner's side: host_helper
# requests against a temporary site tree and stand-in helpers, run
# unprivileged with the runner's root-only gate stripped. What is pinned:
#   - a request for a helper and first word in the runner's table runs that
#     helper with exactly those words and the request's input text, and its
#     output and exit code are the request's;
#   - a helper, first word or word outside the table and pattern is refused
#     with exit 2 and nothing run, and so is a helper that is missing or that
#     somebody else could write;
#   - a tick carries helper requests out before the converge, and a helper
#     request alone starts no converge;
#   - a request that lands while the pass runs is carried out in that pass;
#   - the dispatcher (utils/root_request.php) is never reached for this kind.

set -u
# This box's own apt must not hold a tick here.
export JOINERY_PACKAGE_RUN=no
TOOLS="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)/maintenance_scripts/install_tools"
RUNNER="$TOOLS/_plugin_installers_start.sh"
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

PH="$T/public_html"
Q="$T/cache/root_requests"
H="$T/sbin"
mkdir -p "$PH/plugins" "$PH/utils" "$T/config" "$Q" "$T/logs" "$T/maintenance_scripts/install_tools" "$H"
cp "$TOOLS"/*.sh "$T/maintenance_scripts/install_tools/" 2>/dev/null || true
echo 0.8.999 > "$PH/VERSION"
echo '<?php' > "$T/config/Globalvars_site.php"
# The dispatcher must never be reached for this kind.
printf '<?php\necho "DISPATCHER RAN\\n"; exit(0);\n' > "$PH/utils/root_request.php"
sed 's/\[\[ "$(id -u)" == "0" \]\] || return 0//' "$RUNNER" > "$T/nogate.sh"
export JOINERY_HOST_HELPER_DIR="$H"
export JOINERY_CONVERGER_ENTRY=/dev/null
# The converge in the later sections runs one plugin installer; its package check passes.
printf '<?php\nexit(0);\n' > "$T/verify.php"
export JOINERY_VERIFY_PACKAGE="$T/verify.php"

# helper NAME BODY: a stand-in for a root helper. Each records its words.
helper() {
    printf '#!/bin/bash\necho "%s words:$#:$*" >> "%s/calls"\n%s\n' "$1" "$T" "$2" > "$H/$1"
    chmod 755 "$H/$1"
}
helper joinery-mail-gateway 'case "$1" in
    on) echo GATEWAY_ON ;;
    status) echo "state=off"; exit 3 ;;
    install-cert) echo "cert-bytes:$(wc -c)"; echo CERT_INSTALLED ;;
    csr) echo "second:$2" ;;
esac'
helper joinery-dkim-add 'echo "DKIM_ADDED $1"'
helper joinery-dkim-remove 'echo "DKIM_REMOVED $1"'
helper joinery-mail-listener 'echo "LISTENER $1"'
helper office-editor-ctl 'echo "EDITOR $1"'
helper not-in-the-table 'echo SHOULD-NOT-RUN'

# request ID JSON-ARGS
request() {
    printf '{"kind":"host_helper","args":%s,"requested_by":1,"requested_at":%s}' "$2" "$(date +%s)" > "$Q/$1.json"
}
exitcode() { cat "$Q/$1/$2.exit" 2>/dev/null; }
transcript() { cat "$T/logs/root_requests/$1.log" 2>/dev/null; }
calls() { grep -c "$1" "$T/calls" 2>/dev/null || true; }

N=$(date +%s)
request "$N-b0000001" '{"helper":"joinery-mail-gateway","argv":["on","site1","203.0.113.7,2001:db8::7"]}'
request "$N-b0000002" '{"helper":"joinery-mail-gateway","argv":["status","site1"]}'
request "$N-b0000003" '{"helper":"joinery-mail-gateway","argv":["install-cert","site1"],"stdin":"-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----\n"}'
request "$N-b0000004" '{"helper":"joinery-dkim-add","argv":["example.com"]}'
request "$N-b0000005" '{"helper":"joinery-dkim-remove","argv":["example.com"]}'
request "$N-b0000006" '{"helper":"joinery-mail-listener","argv":["off"]}'
request "$N-b0000007" '{"helper":"office-editor-ctl","argv":["off"]}'
# Refusals.
request "$N-c0000001" '{"helper":"not-in-the-table","argv":["on"]}'
request "$N-c0000002" '{"helper":"../../bin/bash","argv":["-c","id"]}'
request "$N-c0000003" '{"helper":"joinery-mail-gateway","argv":["remove","site1"]}'
request "$N-c0000004" '{"helper":"office-editor-ctl","argv":["start"]}'
request "$N-c0000005" '{"helper":"joinery-mail-gateway","argv":["on","--site=x"]}'
request "$N-c0000006" '{"helper":"joinery-mail-gateway","argv":["on","a b"]}'
request "$N-c0000007" '{"helper":"joinery-mail-gateway","argv":["on","$(id)"]}'
request "$N-c0000008" '{"helper":"joinery-mail-gateway","argv":["on","a\nstatus"]}'
request "$N-c0000009" '{"helper":"joinery-mail-gateway","argv":["on","/etc/passwd"]}'
request "$N-c000000a" '{"helper":"joinery-mail-gateway","argv":["on","1","2","3","4","5","6","7","8"]}'
request "$N-c000000b" '{"helper":"joinery-dkim-add","argv":[]}'
request "$N-c000000c" '{"helper":"joinery-dkim-add","argv":["a.example","b.example"]}'
request "$N-c000000d" '{"helper":"joinery-mail-gateway","argv":"on"}'
request "$N-c000000e" '{"helper":["joinery-mail-gateway"],"argv":["on"]}'
request "$N-c000000f" '{"helper":"joinery-mail-gateway","argv":["on",7]}'
request "$N-c0000010" "$(php -r 'echo json_encode(array("helper" => "joinery-mail-gateway", "argv" => array("install-cert", "site1"), "stdin" => str_repeat("x", 65537)));')"
request "$N-c0000011" '{"helper":"joinery-mail-gateway"}'
request "$N-c0000012" '{"helper":"joinery-mail-gateway","argv":["on;id"]}'
request "$N-c0000013" '{"helper":"joinery-mail-listener","argv":["off","extra"]}'
request "$N-c0000014" '{"helper":"office-editor-ctl","argv":["off","remove"]}'
# Not a request: a name that is not a request id stays where it is.
printf '{"kind":"host_helper"}' > "$Q/stray.json"

echo "== one pass carries out every helper request =="
out=$(timeout 120 bash "$T/nogate.sh" --site-root="$T" 2>&1); rc=$?
chk "the runner exits 0" "$rc" "0"
chk "gateway on: done" "$(exitcode done "$N-b0000001")" "0"
chk "gateway on: the helper got exactly the request's words" "$(grep -c '^joinery-mail-gateway words:3:on site1 203.0.113.7,2001:db8::7$' "$T/calls")" "1"
chk "gateway on: the helper's output is the transcript" "$(transcript "$N-b0000001" | grep -c '^GATEWAY_ON$')" "1"
chk "a helper's own exit code is the request's" "$(exitcode failed "$N-b0000002")" "3"
chk "and its output is kept" "$(transcript "$N-b0000002" | grep -c '^state=off$')" "1"
chk "the input text reaches the helper whole" "$(transcript "$N-b0000003" | grep -c '^cert-bytes:58$')" "1"
chk "install-cert: done" "$(exitcode done "$N-b0000003")" "0"
chk "a helper with no input reads none" "$(transcript "$N-b0000001" | grep -c cert-bytes)" "0"
chk "the signing key helper takes its one word" "$(transcript "$N-b0000004")" "DKIM_ADDED example.com"
chk "and the remover its one" "$(transcript "$N-b0000005")" "DKIM_REMOVED example.com"
chk "the listener" "$(transcript "$N-b0000006")" "LISTENER off"
chk "the editor, off" "$(transcript "$N-b0000007")" "EDITOR off"

echo "== what is refused, with exit 2 and nothing run =="
for id in c0000001 c0000002 c0000003 c0000004 c0000005 c0000006 c0000007 c0000008 c0000009 c000000a c000000b c000000c c000000d c000000e c000000f c0000010 c0000011 c0000012 c0000013 c0000014; do
    chk "$id is refused" "$(exitcode failed "$N-$id")" "2"
done
chk "a helper outside the table never ran" "$(calls not-in-the-table)" "0"
chk "the helpers ran seven times in all, once per good request" "$(wc -l < "$T/calls")" "7"
chk "a first word outside the helper's list names the list" "$(transcript "$N-c0000003" | grep -c 'may be asked for: on off status csr install-cert')" "1"
chk "start is not asked of the editor through the queue" "$(transcript "$N-c0000004" | grep -c 'may be asked for: off')" "1"
chk "the listener takes its verb and nothing after it" "$(transcript "$N-c0000013" | grep -c 'takes exactly one word')" "1"
chk "and so does the editor's command" "$(transcript "$N-c0000014" | grep -c 'takes exactly one word')" "1"
chk "a file that is not a request is left alone, and the queue is looked at once" "$(test -f "$Q/stray.json" && echo kept)|$(printf '%s\n' "$out" | grep -c 'ignoring stray')" "kept|1"
chk "a helper is run under a clock that kills, and the kind is read under one" "$(grep -c 'timeout -k 10 "${HOST_HELPER_TIMEOUT}" "${HOST_HELPER_DIR}/${helper}"' "$RUNNER")|$(grep -c 'kind="$(timeout -k 2 5 php -r' "$RUNNER")" "1|1"
chk "a word that begins with a dash says why" "$(transcript "$N-c0000005" | grep -c 'letter or digit first')" "1"
chk "the dispatcher was never reached" "$(cat "$T"/logs/root_requests/*.log | grep -c 'DISPATCHER RAN')" "0"
chk "no input file is left behind" "$(ls -A "$Q/running" 2>/dev/null | wc -l)" "0"
chk "a helper answering no does not mark the run as failed" "$(cat "$T/cache/host_converger.last" 2>/dev/null | grep -c 'request-failed')" "0"

echo "== a helper that is not root's to trust =="
: > "$T/calls"
chmod 775 "$H/joinery-dkim-add"
request "$N-d0000001" '{"helper":"joinery-dkim-add","argv":["example.com"]}'
mv "$H/joinery-mail-listener" "$H/set-aside"
request "$N-d0000002" '{"helper":"joinery-mail-listener","argv":["on"]}'
mv "$H/office-editor-ctl" "$H/set-aside-2"
ln -s "$H/joinery-dkim-remove" "$H/office-editor-ctl"
request "$N-d0000003" '{"helper":"office-editor-ctl","argv":["off"]}'
timeout 120 bash "$T/nogate.sh" --site-root="$T" >/dev/null 2>&1
chk "a helper its group may write is not run" "$(exitcode failed "$N-d0000001"):$(transcript "$N-d0000001" | grep -c "not root's own file")" "2:1"
chk "a helper that is not installed says so" "$(exitcode failed "$N-d0000002"):$(transcript "$N-d0000002" | grep -c 'not installed on this server')" "2:1"
chk "a link in the helper's place is not followed" "$(exitcode failed "$N-d0000003")" "2"
chk "none of the three ran" "$(wc -l < "$T/calls")" "0"
chmod 755 "$H/joinery-dkim-add"

echo "== a tick takes helper requests first, and they start no converge =="
mkdir -p "$PH/plugins/alphap/install"
printf '{"name":"alphap","host_installer":"install/host.sh"}' > "$PH/plugins/alphap/plugin.json"
printf '#!/bin/bash\ndate +%%s%%N > "%s/installer.at"\necho ran-alphap\n' "$T" > "$PH/plugins/alphap/install/host.sh"
chmod 755 "$PH/plugins/alphap/install/host.sh"
helper joinery-dkim-add 'date +%s%N > "'"$T"'/helper.at"; echo "DKIM_ADDED $1"'
# A first tick, so the next one finds nothing changed.
JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --when-changed --site-root="$T" >/dev/null 2>&1
: > "$T/installer.at"; : > "$T/helper.at"
request "$N-e0000001" '{"helper":"joinery-dkim-add","argv":["quiet.example"]}'
out=$(JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --when-changed --site-root="$T" 2>&1)
chk "a helper request alone is carried out" "$(exitcode done "$N-e0000001")" "0"
chk "and starts no converge" "$(printf '%s\n' "$out" | grep -c 'converging'):$(test -s "$T/installer.at" && echo ran || echo quiet)" "0:quiet"
: > "$T/installer.at"; : > "$T/helper.at"
request "$N-e0000002" '{"helper":"joinery-dkim-add","argv":["first.example"]}'
printf '{"kind":"run_plugin_installer","args":{"plugin":"alphap"},"requested_by":1,"requested_at":%s}' "$(date +%s)" > "$Q/$N-e0000003.json"
out=$(JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --when-changed --site-root="$T" 2>&1)
chk "with an installer request beside it, both are carried out" "$(exitcode done "$N-e0000002"):$(exitcode done "$N-e0000003")" "0:0"
h_at="$(cat "$T/helper.at")"; i_at="$(cat "$T/installer.at")"
chk "and the helper ran before the converge's installer" "$( [ -n "$h_at" ] && [ -n "$i_at" ] && [ "$h_at" -lt "$i_at" ] && echo first || echo late)" "first"

echo "== a plugin's off leaves the next tick to converge in full =="
# The site saves the switch-off only after the answer, so the tick that ran it
# may still read the plugin as on; one back on by the next tick gets its host
# part back then, not a day later.
tick() { JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --when-changed --site-root="$T" 2>&1; }
rm -f "$H/office-editor-ctl"; helper office-editor-ctl 'echo "$1"'
tick >/dev/null; : > "$T/installer.at"
chk "a tick with nothing changed converges nothing" "$(tick | grep -c converging):$(test -s "$T/installer.at" && echo ran || echo quiet)" "0:quiet"
request "$N-e0000004" '{"helper":"office-editor-ctl","argv":["off"]}'
out="$(tick)"
chk "off is carried out" "$(exitcode done "$N-e0000004")" "0"
chk "and the tick that carried it out converges nothing" "$(printf '%s\n' "$out" | grep -c converging):$(test -s "$T/installer.at" && echo ran || echo quiet)" "0:quiet"
tick >/dev/null
chk "and the tick after it runs the installer of a plugin that is on" "$(test -s "$T/installer.at" && echo ran || echo quiet)" "ran"
: > "$T/installer.at"; tick >/dev/null
chk "once, and not at every tick" "$(test -s "$T/installer.at" && echo ran || echo quiet)" "quiet"
helper joinery-mail-listener 'echo "$1"'
request "$N-e0000006" '{"helper":"joinery-mail-listener","argv":["off"]}'
tick >/dev/null; tick >/dev/null
chk "the listener's off, which no installer undoes, starts none" "$(exitcode done "$N-e0000006"):$(test -s "$T/installer.at" && echo ran || echo quiet)" "0:quiet"
request "$N-e0000007" '{"helper":"office-editor-ctl","argv":["off","now"]}'
tick >/dev/null; tick >/dev/null
chk "nor does an off that is refused" "$(exitcode failed "$N-e0000007"):$(test -s "$T/installer.at" && echo ran || echo quiet)" "2:quiet"
request "$N-e0000005" '{"helper":"office-editor-ctl","argv":["off"]}'
JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --site-root="$T" >/dev/null 2>&1
: > "$T/installer.at"; tick >/dev/null
chk "the same after a full run that carried out an off" "$(test -s "$T/installer.at" && echo ran || echo quiet)" "ran"

echo "== the host part of a plugin that is off goes off at a full run =="
# An installer already running as the plugin was switched off puts its part
# back after the off; the next full run takes it off again.
export JOINERY_HOST_PART_ETC="$T/etc"
UNIT="$T/etc/systemd/system/joinery-office-editor-start.path"
part() { # part SITE_ROOT: that site's editor is on, on this server
    mkdir -p "$T/etc/joinery/office_editor" "$(dirname "$UNIT")"
    printf '[Path]\nPathChanged=%s/cache/office_editor_start\n' "$1" > "$UNIT"; : > "$T/etc/joinery/office_editor/installed"; : > "$T/calls"
}
rm -f "$H/office-editor-ctl"; helper office-editor-ctl 'rm -f "'"$T"'/etc/joinery/office_editor/installed"; echo off'
# The database's answer now, for the second look; fixtures have no database.
full() { JOINERY_ACTIVE_PLUGINS="$1" JOINERY_ACTIVE_PLUGINS_NOW="$2" timeout 120 bash "$T/nogate.sh" --site-root="$T" 2>&1; }
part "$T"; out="$(full alphap alphap)"
chk "its helper is run with off, once, and it is said" "$(calls office-editor-ctl):$(calls 'words:1:off'):$(grep -c 'office_editor is off and its host part is on' <<< "$out")" "1:1:1"
: > "$T/installer.at"; full alphap alphap >/dev/null
chk "with the part off, the next full run runs nothing more" "$(calls office-editor-ctl)" "1"
tick >/dev/null; : > "$T/installer.at"; tick >/dev/null
chk "and this off makes no tick converge again" "$(test -s "$T/installer.at" && echo ran || echo quiet)" "quiet"
part "$T"; full "alphap office_editor" alphap >/dev/null
chk "the part of a plugin that is on stays" "$(calls office-editor-ctl)" "0"
part "$T"; full alphap $'alphap\noffice_editor' >/dev/null
chk "so does that of one switched on since the run began" "$(calls office-editor-ctl)" "0"
part /var/www/html/another; full alphap alphap >/dev/null
chk "and another site's, on the same server" "$(calls office-editor-ctl)" "0"
part "$T"; helper office-editor-ctl 'echo "Apache says no"; exit 1'
out="$(full alphap alphap)"
chk "an off that fails is said, and the run goes on to the installers" "$(grep -c 'office-editor-ctl off ended with 1' <<< "$out"):$(grep -c 'alphap: running' <<< "$out")" "1:1"
part "$T"; chmod 777 "$H/office-editor-ctl"; full alphap alphap >/dev/null
chk "a helper somebody else could write is not run" "$(calls office-editor-ctl)" "0"
chmod 755 "$H/office-editor-ctl"
# A site with no plugin on at all, and one whose database does not answer:
# read_active_plugins stands in, since JOINERY_ACTIVE_PLUGINS cannot be empty.
standin() { sed "s/^read_active_plugins() {\$/read_active_plugins() { $1; }\nread_active_plugins_real() {/" "$T/nogate.sh" > "$T/standin.sh"
    env -u JOINERY_ACTIVE_PLUGINS -u JOINERY_ACTIVE_PLUGINS_NOW timeout 120 bash "$T/standin.sh" --site-root="$T" 2>&1; }
part "$T"; out="$(standin 'return 0')"
chk "with no plugin on at all it still goes off" "$(calls office-editor-ctl):$(grep -c 'no active plugins' <<< "$out")" "1:1"
part "$T"; out="$(standin 'return 3')"
chk "a database that does not answer is not every plugin off" "$(calls office-editor-ctl):$(grep -c 'could not read the site database' <<< "$out")" "0:1"
unset JOINERY_HOST_PART_ETC

echo "== a request that lands during the pass is carried out in it =="
# The helper itself queues the next request, as a press during the pass would.
NEXT='{"kind":"host_helper","args":{"helper":"joinery-dkim-remove","argv":["two.example"]},"requested_by":1,"requested_at":1}'
printf '%s' "$NEXT" > "$T/next.json"
helper joinery-dkim-add 'echo "DKIM_ADDED $1"
[ "$1" = "one.example" ] && cp "'"$T"'/next.json" "'"$Q"'/$2.json"
exit 0'
# The stand-in takes the next request id as a second word; the real helper takes one.
sed -i 's/joinery-dkim-add|joinery-dkim-remove) echo "-" ;;/joinery-dkim-remove) echo "-" ;; joinery-dkim-add) echo "one.example" ;;/' "$T/nogate.sh"
sed -i 's/^HOST_HELPER_MORE_WORDS="joinery-mail-gateway"$/HOST_HELPER_MORE_WORDS="joinery-mail-gateway joinery-dkim-add"/' "$T/nogate.sh"
request "$N-f0000001" '{"helper":"joinery-dkim-add","argv":["one.example","'"$N"'-f0000002"]}'
timeout 120 bash "$T/nogate.sh" --site-root="$T" >/dev/null 2>&1
chk "the second request did not wait for the next tick" "$(exitcode done "$N-f0000002"):$(transcript "$N-f0000002")" "0:DKIM_REMOVED two.example"
request "$N-f0000003" '{"helper":"joinery-dkim-add","argv":["one.example","'"$N"'-f0000004"]}'
JOINERY_ACTIVE_PLUGINS=alphap timeout 120 bash "$T/nogate.sh" --when-changed --site-root="$T" >/dev/null 2>&1
chk "nor on a tick with nothing to converge" "$(exitcode done "$N-f0000004")" "0"

echo
echo "host_helper_request gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
