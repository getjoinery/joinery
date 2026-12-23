#!/bin/bash
# @joinery-test
# name: top_processes
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/top_processes.sh]
#
# top_processes.sh is what the agent's top_processes observe word runs as root
# (specs/agent_recipes_and_vocabulary.md, the 2026-12-18 entry). This gate
# pins its contract against a fixture machine read twice: what each process
# and each systemd unit used between the two readings; the lists capped; a
# program's short name cut to a safe set and never its command line; a person's
# account never named; the kernel's kill record read from its own two lines and
# nothing else of the journal; and the script runs no write.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/top_processes.sh"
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
jv() { python3 -c 'import json,sys
d=json.load(open(sys.argv[1]))
for k in sys.argv[2].split("."):
    d=d[int(k)] if isinstance(d,list) else d[k]
print(json.dumps(d) if isinstance(d,(list,dict,bool)) else d)' "$1" "$2" 2>/dev/null; }
F="$T/fx"
TCK="$(getconf CLK_TCK)"; PAGE_KB=$(( $(getconf PAGESIZE) / 1024 ))

# proc WHICH PID NAME UTIME STIME STARTTICKS RSSPAGES UID CGROUP
proc() {
    local d="$F/$1/proc/$2"
    mkdir -p "$d"
    printf '%s (%s) S 1 %s %s 0 -1 4194560 100 0 0 0 %s %s 0 0 20 0 1 0 %s 1000000 %s 18446744073709551615 0 0 0 0 0 0 0 0\n' \
        "$2" "$3" "$2" "$2" "$4" "$5" "$6" "$7" > "$d/stat"
    printf 'Name:\tx\nUid:\t%s\t%s\t%s\t%s\nGid:\t0\t0\t0\t0\n' "$8" "$8" "$8" "$8" > "$d/status"
    printf '0::%s\n' "$9" > "$d/cgroup"
    printf 'make\0-j1\0PASSWORD=hunter2\0/home/alice/secret-plan.txt\0' > "$d/cmdline"
}
# unit WHICH PATH USEC
unit() {
    mkdir -p "$F/$1/cgroup/$2"
    printf 'usage_usec %s\nuser_usec 1\nsystem_usec 1\n' "$3" > "$F/$1/cgroup/$2/cpu.stat"
}
build() {
    rm -rf "$F"; mkdir -p "$F/a/proc" "$F/b/proc" "$F/a/cgroup" "$F/b/cgroup"
    echo 3000 > "$F/window_ms"; echo 1 > "$F/cpus"; echo 999 > "$F/self"
    printf 'root:x:0:0:root:/root:/bin/bash\nwww-data:x:33:33::/var/www:/usr/sbin/nologin\npostgres:x:110:110::/var/lib/postgresql:/bin/bash\nalice:x:1001:1001:Alice Example:/home/alice:/bin/bash\nBad Name:x:44:44::/:/bin/false\n' > "$F/passwd"
    # Up 1000 s, then 1003 s. Whole machine over the window: 240 user, 30 system, 15 idle, 9 iowait, 6 steal.
    echo "1000.00 900.00" > "$F/a/proc/uptime"; echo "1003.00 900.10" > "$F/b/proc/uptime"
    echo "cpu  5000 0 1000 90000 100 0 0 50 0 0" > "$F/a/proc/stat"
    echo "cpu  5200 40 1020 90015 109 4 6 56 0 0" > "$F/b/proc/stat"
    echo "1.71 1.68 1.72 3/250 4242" > "$F/b/proc/loadavg"
    printf 'MemTotal:        2009856 kB\nMemFree:          100000 kB\nMemAvailable:     400000 kB\nSwapTotal:       2009084 kB\nSwapFree:        1700000 kB\n' > "$F/b/proc/meminfo"
    local t=$TCK
    # A compiler that used 2.7 s of the 3 s window.
    proc a 100 cc1 $((10*t)) $((1*t)) $((900*t)) 50000 0 /system.slice/joinery-package-fix-auto.service
    proc b 100 cc1 $((12*t+t*6/10)) $((1*t+t/10)) $((900*t)) 60000 0 /system.slice/joinery-package-fix-auto.service
    # The database: no processor, the most memory.
    proc a 200 postgres 500 500 $((10*t)) 90000 110 /system.slice/system-postgresql.slice/postgresql@18-main.service
    proc b 200 postgres 500 500 $((10*t)) 90000 110 /system.slice/system-postgresql.slice/postgresql@18-main.service
    # Started inside the window: its whole life counts.
    proc b 300 sh $((t*3/10)) 0 $((1001*t)) 500 33 /system.slice/apache2.service
    # A person's process: never their account's name, and a session scope.
    proc a 400 vim 100 0 $((500*t)) 3000 1001 /user.slice/user-1001.slice/session-7.scope
    proc b 400 vim $((100+t*3/10)) 0 $((500*t)) 3000 1001 /user.slice/user-1001.slice/session-7.scope
    # A kernel thread: no memory, no unit.
    proc a 2 kswapd0 0 100 0 0 0 /
    proc b 2 kswapd0 0 $((100+t*6/10)) 0 0 0 /
    unit a system.slice/joinery-package-fix-auto.service 1000000
    unit b system.slice/joinery-package-fix-auto.service 3850000
    unit a system.slice/system-postgresql.slice/postgresql@18-main.service 700000
    unit b system.slice/system-postgresql.slice/postgresql@18-main.service 700000
    unit a user.slice/user-1001.slice/session-7.scope 50000
    unit b user.slice/user-1001.slice/session-7.scope 350000
    # A unit under a unit is its parent's: user@1001.service already counts it.
    unit a user.slice/user-1001.slice/user@1001.service 10000
    unit b user.slice/user-1001.slice/user@1001.service 70000
    unit a user.slice/user-1001.slice/user@1001.service/app.slice/inner.service 10000
    unit b user.slice/user-1001.slice/user@1001.service/app.slice/inner.service 9990000
    cat > "$F/journal" <<'J'
1797600000.100000 build kernel: oom-kill:constraint=CONSTRAINT_NONE,nodemask=(null),cpuset=/,mems_allowed=0,global_oom,task_memcg=/system.slice/joinery-package-fix-auto.service,task=cc1plus,pid=5151,uid=0
1797600000.200000 build kernel: Out of memory: Killed process 5151 (cc1plus) total-vm:1900000kB, anon-rss:1200000kB, file-rss:0kB, shmem-rss:0kB, UID:0 pgtables:2400kB oom_score_adj:0
1797600000.300000 build kernel: oom_reaper: reaped process 5151 (cc1plus), now anon-rss:0kB, file-rss:0kB, shmem-rss:0kB
1797610000.100000 build kernel: oom-kill:constraint=CONSTRAINT_MEMCG,nodemask=(null),cpuset=/,mems_allowed=0,oom_memcg=/system.slice/php8.5-fpm.service,task_memcg=/system.slice/php8.5-fpm.service,task=php-fpm8.5,pid=6262,uid=33
1797610000.200000 build kernel: Memory cgroup out of memory: Killed process 6262 (php-fpm8.5) total-vm:500000kB, anon-rss:300000kB, file-rss:10kB, shmem-rss:0kB, UID:33 pgtables:900kB oom_score_adj:0
1797620000.100000 build kernel: EXT4-fs (sda): mounted filesystem alice@example.com secret-plan
J
}
ask() { TOP_PROCESSES_FIXTURE="$F" bash "$SCRIPT" "$@" > "$T/out.json" 2> "$T/err"; echo $?; }
row() { python3 -c 'import json,sys
d=json.load(open(sys.argv[1]))
for r in d[sys.argv[2]]:
    if r.get("name")==sys.argv[3] or r.get("unit")==sys.argv[3]:
        print("|".join(str(r[k]) for k in sys.argv[4].split(","))); break' "$T/out.json" "$1" "$2" "$3" 2>/dev/null; }

echo "=== One machine, read twice ==="
build; rc=$(ask)
chk "it answers as one line of JSON with exactly its keys" \
    "$rc|$(wc -l < "$T/out.json")|$(python3 -c 'import json,sys; print(",".join(sorted(json.load(open(sys.argv[1])).keys())))' "$T/out.json")" \
    "0|1|by_cpu,by_memory,container,cpu,cpus,generated_at,load,memory,oom,read,units,window_ms"
chk "the machine: processors, load, the window, memory and swap" \
    "$(jv "$T/out.json" read)|$(jv "$T/out.json" container)|$(jv "$T/out.json" cpus)|$(jv "$T/out.json" load)|$(jv "$T/out.json" window_ms)|$(jv "$T/out.json" memory.total_kb)|$(jv "$T/out.json" memory.available_kb)|$(jv "$T/out.json" memory.swap_total_kb)|$(jv "$T/out.json" memory.swap_free_kb)" \
    "true|false|1|[1.71, 1.68, 1.72]|3000|2009856|400000|2009084|1700000"
chk "where the whole machine's processor time went: user, system, waiting on the disk, taken by the host, idle" \
    "$(jv "$T/out.json" cpu.user_pct)|$(jv "$T/out.json" cpu.system_pct)|$(jv "$T/out.json" cpu.iowait_pct)|$(jv "$T/out.json" cpu.steal_pct)|$(jv "$T/out.json" cpu.idle_pct)" "80|10|3|2|5"
chk "the process that used the most processor in the window is first, with its account, unit, memory and age" \
    "$(jv "$T/out.json" by_cpu.0.name)|$(row by_cpu cc1 user,unit,cpu_pct,rss_kb,age_seconds)" \
    "cc1|root|joinery-package-fix-auto.service|90|$((60000*PAGE_KB))|103"
chk "a process that started inside the window counts its whole life; a system account is named" "$(row by_cpu sh user,unit,cpu_pct,age_seconds)" "www-data|apache2.service|10|2"
chk "a kernel thread has no unit" "$(row by_cpu kswapd0 user,unit,cpu_pct,rss_kb)" "root|-|20|0"
chk "a person's account is a number, never its name, and a login session has no number" "$(row by_cpu vim user,unit,cpu_pct)|$(grep -c -i alice "$T/out.json")|$(grep -c -E 'session-[0-9]' "$T/out.json")" "uid 1001|session.scope|10|0|0"
chk "a process that used no processor is not in the processor list" "$(row by_cpu postgres user)" ""
chk "the process holding the most memory is first in the memory list; one holding none is left out" \
    "$(jv "$T/out.json" by_memory.0.name)|$(row by_memory postgres user,unit,cpu_pct,rss_kb)|$(row by_memory kswapd0 user)" \
    "postgres|postgres|postgresql@18-main.service|0|$((90000*PAGE_KB))|"
chk "units: what each used with everything under it, the most first; one that used nothing left out" \
    "$(jv "$T/out.json" units.0.unit)|$(row units joinery-package-fix-auto.service cpu_pct)|$(row units session.scope cpu_pct)|$(row units postgresql@18-main.service cpu_pct)" \
    "joinery-package-fix-auto.service|95|10|"
chk "  a unit under a unit is counted by its parent alone" "$(row units user@1001.service cpu_pct)|$(grep -c inner.service "$T/out.json")" "2|0"
chk "the kernel's kills for memory: how many, the newest first, with the program, its unit and the memory it held" \
    "$(jv "$T/out.json" oom.read)|$(jv "$T/out.json" oom.days)|$(jv "$T/out.json" oom.count)|$(jv "$T/out.json" oom.kills.0)|$(jv "$T/out.json" oom.kills.1)" \
    'true|7|2|{"at": 1797610000, "name": "php-fpm8.5", "unit": "php8.5-fpm.service", "rss_kb": 300000}|{"at": 1797600000, "name": "cc1plus", "unit": "joinery-package-fix-auto.service", "rss_kb": 1200000}'
chk "no command line, no process number, and no other line of the journal leaves" \
    "$(grep -c -e hunter2 -e PASSWORD -e secret-plan -e example.com -e EXT4 -e 5151 -e 6262 -e '"pid"' -e total-vm "$T/out.json")" "0"

echo "=== Names a process chose for itself ==="
build
proc a 500 'a) R 1 (b" <i>x\y' 0 0 $((800*TCK)) 100 0 '/system.slice/odd"name\x2d<b>.service'
proc b 500 'a) R 1 (b" <i>x\y' $((TCK*2)) 0 $((800*TCK)) 100 0 '/system.slice/odd"name\x2d<b>.service'
proc a 501 'two
lines' 0 0 $((800*TCK)) 100 44 /
proc b 501 'two
lines' $((TCK*3/2)) 0 $((800*TCK)) 100 44 /
printf '1797630000.1 build kernel: Out of memory: Killed process 7 (a"b <i>) total-vm:1kB, anon-rss:77kB, file-rss:0kB\n' >> "$F/journal"
rc=$(ask)
chk "a name holding brackets, quotes, markup or a line end is cut to safe characters, and the answer is still JSON" \
    "$rc|$(jv "$T/out.json" by_cpu.1.name)|$(jv "$T/out.json" by_cpu.1.unit)|$(jv "$T/out.json" by_cpu.1.cpu_pct)|$(jv "$T/out.json" by_cpu.2.name)|$(jv "$T/out.json" by_cpu.2.cpu_pct)" \
    '0|a??R?1??b???i?x?|odd?name?x2d?b?.service|66|two?lines|50'
chk "  an account whose name is not an account's name is a number" "$(jv "$T/out.json" by_cpu.2.user)" "uid 44"
chk "  a killed program's name too, and a kill the kernel gave no unit for has none" "$(jv "$T/out.json" oom.kills.0)|$(jv "$T/out.json" oom.count)" \
    '{"at": 1797630000, "name": "a?b??i?", "unit": "-", "rss_kb": 77}|3'

build
proc a 999 bash 0 0 $((999*TCK)) 900 0 /system.slice/joinery-agent.service
proc b 999 bash $((TCK*29/10)) 0 $((999*TCK)) 900 0 /system.slice/joinery-agent.service
printf '%s\n' \
    '1797650000.1 build kernel: oom-kill:constraint=CONSTRAINT_NONE,nodemask=(null),cpuset=/,mems_allowed=0,global_oom,task_memcg=/system.slice/victim.service,task=honest,pid=6262,uid=33' \
    '1797650000.2 build kernel: oom-kill:constraint=CONSTRAINT_NONE,nodemask=(null),cpuset=/,mems_allowed=0,global_oom,task_memcg=/system.slice/hostile.service,task=x,pid=6262,pid=7373,uid=0' \
    '1797650000.3 build kernel: Out of memory: Killed process 6262 (honest) total-vm:1kB, anon-rss:5kB, file-rss:0kB' \
    '1797650000.4 build kernel: Out of memory: Killed process 7373 (x,pid=6262) total-vm:1kB, anon-rss:6kB, file-rss:0kB' \
    '1797650009.1 build kernel: Out of memory: Killed process 6262 (later) total-vm:1kB, anon-rss:7kB, file-rss:0kB' >> "$F/journal"
rc=$(ask)
chk "the script's own process is in neither list" "$(jv "$T/out.json" by_cpu.0.name)|$(row by_cpu bash user)|$(row by_memory bash user)" "cc1||"
chk "a program named to look like another process's number cannot file its unit under that process" \
    "$(jv "$T/out.json" oom.kills.2.name)|$(jv "$T/out.json" oom.kills.2.unit)|$(jv "$T/out.json" oom.kills.1.name)|$(jv "$T/out.json" oom.kills.1.unit)" \
    "honest|victim.service|x?pid?6262|hostile.service"
chk "  and a later kill of a reused process number takes no unit from the earlier one" "$(jv "$T/out.json" oom.kills.0.name)|$(jv "$T/out.json" oom.kills.0.unit)" "later|-"

echo "=== Caps ==="
build
for i in $(seq 1 14); do
    proc a $((600+i)) "w$i" 0 0 $((800*TCK)) $((100+i)) 0 "/system.slice/u$i.service"
    proc b $((600+i)) "w$i" $((i*3)) 0 $((800*TCK)) $((100+i)) 0 "/system.slice/u$i.service"
    unit a "system.slice/u$i.service" 0; unit b "system.slice/u$i.service" $((i*30000))
    printf '%s.1 build kernel: Out of memory: Killed process %s (k%s) total-vm:1kB, anon-rss:%skB, file-rss:0kB\n' "$((1797640000+i))" "$i" "$i" "$i" >> "$F/journal"
done
rc=$(ask)
chk "ten processes in each list, five units, the last ten kills with all of them counted" \
    "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(len(d["by_cpu"]), len(d["by_memory"]), len(d["units"]), len(d["oom"]["kills"]), d["oom"]["count"], d["oom"]["kills"][0]["name"], d["oom"]["kills"][9]["name"])' "$T/out.json")" \
    "10 10 5 10 16 k14 k5"

echo "=== What it cannot read ==="
build; rm "$F/journal"; rc=$(ask)
chk "a journal this run cannot read: the kills are not read, the rest is" "$rc|$(jv "$T/out.json" oom)|$(jv "$T/out.json" by_cpu.0.name)" '0|{"read": false}|cc1'
build; : > "$F/journal"; rc=$(ask)
chk "a journal with no kill in it: none, and read" "$(jv "$T/out.json" oom)" '{"read": true, "days": 7, "count": 0, "kills": []}'
build; touch "$F/dockerenv"; rc=$(ask)
chk "inside a container the processes are its own and the kernel's kill record, its host's, is not read" \
    "$rc|$(jv "$T/out.json" container)|$(jv "$T/out.json" oom)|$(jv "$T/out.json" by_cpu.0.name)|$(grep -c -e cc1plus -e php-fpm "$T/out.json")" '0|true|{"read": false}|cc1|0'
build; rm -rf "$F/a/cgroup" "$F/b/cgroup"; rc=$(ask)
chk "a machine with no unit tree: no units, the rest as before" "$rc|$(jv "$T/out.json" units)|$(jv "$T/out.json" by_cpu.0.name)" "0|[]|cc1"
build; proc b 7777 goner 600 0 100100 10 0 /system.slice/x.service; rm "$F/b/proc/7777/status" "$F/b/proc/7777/cgroup"; rc=$(ask)
chk "a process that ended while it was read: no error in the answer, and its row says unknown" \
    "$rc|$(jv "$T/out.json" read)|$(wc -c < "$T/err")|$(row by_cpu goner user,unit)" "0|true|0|?|-"
build; rm "$F/a/proc/stat"; rc=$(ask)
chk "a /proc this run cannot read: it says so" "$rc|$(jv "$T/out.json" read)|$(jv "$T/out.json" reason)" "0|false|unreadable"
build; rc=$(ask cc1)
chk "an argument is refused and nothing is said: it takes none" "$rc|$(wc -c < "$T/out.json")|$(grep -c '^Usage' "$T/err")" "2|0|1"

echo "=== The script itself ==="
chk "the fixture is honoured only when this is not root" "$(grep -c '"$(id -u)" != "0" && -n "${TOP_PROCESSES_FIXTURE:-}"' "$SCRIPT")" "1"
chk "after the argument check its error stream is closed off, so no command can write into the answer" \
    "$(grep -c '^exec 2>/dev/null$' "$SCRIPT")|$(awk '/^exec 2>\/dev\/null$/{e=NR} /Usage: bash top_processes.sh \(no arguments\)" >&2/{u=NR} END{print (u>0 && e>u) ? "after" : "before"}' "$SCRIPT")" "1|after"
chk "it never opens a command line, an environment, a working directory or an open file" \
    "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -e cmdline -e environ -e '/cwd' -e '/exe' -e '/fd' -e 'ps ' -e 'top ')" "0"
chk "it runs nothing that writes or stops: no kill, renice, tee, rm, mv, systemctl, or redirect to a file" \
    "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -E '(^|[;&|(][[:space:]]*)(kill|pkill|renice|tee|rm|mv|cp|systemctl|sed -i)[[:space:]]|>[[:space:]]*/(etc|var|lib|proc|sys|usr|run|tmp)')" "0"

echo
echo "RESULT: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
