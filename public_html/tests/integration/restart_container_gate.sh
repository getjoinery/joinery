#!/bin/bash
# @joinery-test
# name: restart_container
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/restart_container.sh, maintenance_scripts/install_tools/_site_run_spec.sh]
#
# restart_container.sh is what the agent's restart_container operate word runs
# as root on a Docker host (specs/agent_recipes_and_vocabulary.md, First
# words), and what service_health repairs a container with. This gate pins its
# contract: only a container on the host's own list (its name is its SITENAME)
# is restarted; a name that fails the pattern, a container the operator runs,
# or one planted with another site's SITENAME is refused and nothing changes;
# the only verb that changes anything is restart; the site's agent is held
# between two jobs first, and never keeps the repair from happening; and the
# object always has every key. Every docker call goes to a stub.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/restart_container.sh"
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
        if ($argv[3] === "keys") { echo is_array($v) ? implode(",", array_keys($v)) : "NOTOBJ"; exit; }
        echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : json_encode($v));
    ' "$1" "$2" "${3:-value}"
}

mkdir -p "$T/bin"
cat > "$T/bin/docker" <<STUB
#!/bin/bash
[ "\$1" = exec ] && { echo "exec \$2 \$6" >> "$T/calls"; [ "\$6" = joinery-agent-hold ] && exit "\${STUB_HOLD_RC:-0}"; exit 0; }
echo "\$*" >> "$T/calls"
case "\$1" in
    ps) printf 'siteone\nimpostor\npostgres\n' ;;
    restart)
        rc=\${STUB_RESTART_RC:-0}
        [ "\$rc" = 0 ] && touch "$T/was_restarted"
        exit \$rc ;;
    inspect)
        case "\$3" in
            *Config.Env*) case "\$4" in siteone) echo SITENAME=siteone ;; impostor) echo SITENAME=siteone ;; *) echo PATH=/bin ;; esac ;;
            *State.Status*) [ -f "$T/was_restarted" ] && echo running || echo exited ;;
            *State.Health*) echo none ;;
        esac ;;
esac
STUB
chmod +x "$T/bin/docker"

echo "=== A container off the host's own list is refused, and nothing is restarted ==="
for bad in "postgres" "impostor" "absent" "Siteone" "siteone;reboot" "../x" ""; do
    rm -f "$T/calls"
    out="$(PATH="$T/bin:$PATH" bash "$SCRIPT" "$bad" 2>"$T/err")"; rc=$?
    chk "refused: '$bad' (exit 2)" "$rc" "2"
    chk "refused: '$bad' printed no object" "$(printf '%s' "$out" | wc -c)" "0"
    chk "refused: '$bad' restarted nothing" "$(cat "$T/calls" 2>/dev/null | grep -c '^restart')" "0"
    chk "refused: '$bad' said why" "$(grep -c 'is not a container this node will restart' "$T/err")" "1"
done

echo "=== One of ours is restarted, and the object says before and after ==="
rm -f "$T/calls" "$T/was_restarted"
PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2> "$T/err"; rc=$?
chk "exit 0" "$rc" "0"
chk "nothing on stderr" "$(wc -c < "$T/err")" "0"
chk "every key present, in order" "$(jv "$T/out.json" "" keys)" "container,before,restarted,after,agent_job_cut_off"
chk "before exited, after running" "$(jv "$T/out.json" before.state)/$(jv "$T/out.json" after.state)" "exited/running"
chk "restarted true" "$(jv "$T/out.json" restarted)" "true"
chk "restart ran once, naming the container" "$(grep -c '^restart siteone$' "$T/calls")" "1"
chk "no other verb but ps, inspect and restart, and the agent's hold" "$(grep -v -E '^(ps |inspect |exec siteone joinery-agent-hold$|restart siteone$)' "$T/calls" | wc -l)" "0"
chk "its agent is held between two jobs before that restart" "$(grep -E '^(exec|restart)' "$T/calls" | tr '\n' '|')" "exec siteone joinery-agent-hold|restart siteone|"
rm -f "$T/calls" "$T/was_restarted"
# Both streams, as the agent keeps them (its script.go).
STUB_HOLD_RC=75 PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2>&1
chk "an agent at work does not keep the repair from happening: restarted, and all it prints is one JSON object that says so" "$(jv "$T/out.json" restarted)|$(jv "$T/out.json" agent_job_cut_off)" "true|true"
rm -f "$T/calls" "$T/was_restarted"
STUB_HOLD_RC=126 PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2>&1
chk "nor does a container that answers no exec, and nothing is said of a job" "$(jv "$T/out.json" restarted)|$(jv "$T/out.json" agent_job_cut_off)" "true|false"

echo "=== The host's outbound limits are put back after a restart ==="
printf '#!/bin/bash\necho "systemctl $*" >> "%s/limits"; echo noise; exit "${STUB_LIMITS_RC:-0}"\n' "$T" > "$T/bin/systemctl"; chmod +x "$T/bin/systemctl"
rm -f "$T/calls" "$T/was_restarted" "$T/limits"
RESTART_CONTAINER_ETC="$T/etc" PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2>/dev/null
chk "a host without the unit is asked nothing" "$([ -e "$T/limits" ] && cat "$T/limits" || echo none)" "none"
mkdir -p "$T/etc/systemd/system"; : > "$T/etc/systemd/system/joinery-limits.service"
rm -f "$T/calls" "$T/was_restarted"
RESTART_CONTAINER_ETC="$T/etc" STUB_LIMITS_RC=1 PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2>/dev/null; rc=$?
chk "the unit is started once" "$(cat "$T/limits")" "systemctl start joinery-limits.service"
chk "its failure changes neither the answer nor the object" "$rc:$(jv "$T/out.json" restarted)" "0:true"
rm -f "$T/calls" "$T/was_restarted" "$T/limits"
RESTART_CONTAINER_ETC="$T/etc" STUB_RESTART_RC=1 PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > /dev/null 2>&1
chk "a refused restart leaves them alone" "$([ -e "$T/limits" ] && echo asked || echo none)" "none"

echo "=== A refused restart is reported, not hidden ==="
rm -f "$T/calls" "$T/was_restarted"
STUB_RESTART_RC=1 PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/refused.json" 2>/dev/null; rc=$?
chk "still exit 0 with an object" "$rc/$(jv "$T/refused.json" container)" "0/siteone"
chk "restarted false" "$(jv "$T/refused.json" restarted)" "false"
chk "and its agent goes on" "$(grep -E '^(exec|restart)' "$T/calls" | tr '\n' '|')" "exec siteone joinery-agent-hold|restart siteone|exec siteone joinery-agent-release|"

echo "=== On the site container engine: restarted by podman, never docker ==="
cp "$T/bin/docker" "$T/bin/podman"
printf '#!/bin/bash\necho "docker $*" >> "%s/direct"\nexit 1\n' "$T" > "$T/bin/docker"
chmod +x "$T/bin/podman" "$T/bin/docker"
rm -f "$T/calls" "$T/was_restarted"
JOINERY_SITE_ENGINE_KIND=podman PATH="$T/bin:$PATH" bash "$SCRIPT" siteone > "$T/out.json" 2>/dev/null; rc=$?
chk "exit 0, restarted, exited then running" "$rc:$(jv "$T/out.json" restarted):$(jv "$T/out.json" before.state)/$(jv "$T/out.json" after.state)" "0:true:exited/running"
chk "podman restarted it once" "$(grep -c '^restart siteone$' "$T/calls")" "1"
chk "nothing reached docker" "$([ -s "$T/direct" ] && cat "$T/direct" || echo none)" "none"

echo "=== Static pins ==="
CODE="$(grep -v -E '^\s*#' "$SCRIPT")"
chk "the name pattern is the agent's site pattern" "$(grep -c '\^\[a-z0-9\]\[a-z0-9_-\]{0,49}\$' "$SCRIPT")" "1"
chk "no engine verb but ps, inspect and restart" "$(printf '%s\n' "$CODE" | grep -o -E '(docker|"\$ENGINE"|site_engine) [a-z]+' | sed 's/^[^ ]* //' | sort -u | tr '\n' ' ')" "inspect ps restart "
chk "no rm, stop, kill, exec, pull or run" "$(printf '%s\n' "$CODE" | grep -c -E '(docker|"\$ENGINE"|site_engine) (rm|stop|kill|exec|pull|run|volume|system)')" "0"
chk "every engine call goes to the engine this host's sites run on" "$(printf '%s\n' "$CODE" | grep -c -E '(^|[^_a-z-])docker (ps|inspect|restart)')" "0"
chk "exit 0 is the last thing it does" "$(tail -n 1 "$SCRIPT")" "exit 0"

echo
echo "restart_container gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
