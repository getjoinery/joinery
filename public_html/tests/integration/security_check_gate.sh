#!/bin/bash
# @joinery-test
# name: security_check
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 120
# covers: [maintenance_scripts/sysadmin_tools/security_check.sh]
#
# Which security fixes a machine is waiting for, looked for every hour
# (specs/fleet_security_patching.md WP1). security_check.sh refreshes the
# package lists when they are old, simulates a full upgrade, and records each
# package that the machine's own automatic-update policy would take: a
# -security pocket, or an outside repository 51joinery-platform-repos names
# (Docker's among them, shown by its label), and records a newer Docker release
# series than the one installed apart.
# This gate drives it against a stand-in apt-get and systemctl, as an
# unprivileged user under SECURITY_CHECK_ROOT.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/security_check.sh"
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
if [ "$(id -u)" = "0" ]; then
    echo "  SKIP: run unprivileged; as root the fixture root is ignored and the machine's own paths would be used"
    echo "RESULT: 0 passed, 0 failed"; exit 0
fi

R="$T/root"; STUB="$T/s"
export SECURITY_CHECK_ROOT="$R" STUB
mkdir -p "$T/bin" "$STUB" "$R/var/lib/apt/lists" "$R/etc/apt/apt.conf.d"
# $STUB/unreachable: a mirror that does not answer ("some": another one does), as
# apt 3.2 behaves: a warning, the old lists kept and exit 0, or exit 100 where
# APT::Update::Error-Mode=any is asked.
# The lists it fetches carry the time of the test's own clock (date, below).
cat > "$T/bin/apt-get" <<'EOF'
#!/bin/bash
echo "$*" >> "$STUB/calls"
case "$*" in
  *update*) [ -f "$STUB/update_fails" ] && { echo "E: Could not get lock /var/lib/apt/lists/lock"; exit 100; }
            if [ -f "$STUB/unreachable" ]; then
                l=W; rc=0; case "$*" in *"-o APT::Update::Error-Mode=any"*) l=E; rc=100 ;; esac
                [ "$(cat "$STUB/unreachable")" = some ] && touch -d "@$(date +%s)" "$SECURITY_CHECK_ROOT/var/lib/apt/lists/archive.ubuntu.com_dists_noble-security_main_binary-amd64_Packages"
                echo "$l: Failed to fetch http://mirror.example/ubuntu/dists/noble-security/InRelease  Could not connect to mirror.example:80 (192.0.2.1). - connect (111: Connection refused)"
                echo "$l: Some index files failed to download. They have been ignored, or old ones used instead."
                exit $rc
            fi
            touch -d "@$(date +%s)" "$SECURITY_CHECK_ROOT/var/lib/apt/lists/archive.ubuntu.com_dists_noble-security_main_binary-amd64_Packages"; exit 0 ;;
  *-s*dist-upgrade*) [ -f "$STUB/sim_fails" ] && { echo "E: broken"; exit 100; }; cat "$STUB/sim" ;;
esac
EOF
cat > "$T/bin/systemctl" <<'EOF'
#!/bin/bash
echo "$*" >> "$STUB/systemctl"
case "$1" in is-enabled|is-active) [ -f "$STUB/timer_on" ] ;; enable) touch "$STUB/timer_on" ;; disable) rm -f "$STUB/timer_on" ;; esac
EOF
# needrestart lists what $STUB/stale holds; pgrep finds a package run where $STUB/apt_busy exists.
cat > "$T/bin/needrestart" <<'EOF2'
#!/bin/bash
[ -f "$STUB/stale" ] && sed 's/^/NEEDRESTART-SVC: /' "$STUB/stale"
exit 0
EOF2
cat > "$T/bin/pgrep" <<'EOF2'
#!/bin/bash
[ -f "$STUB/apt_busy" ]
EOF2
chmod 755 "$T/bin/apt-get" "$T/bin/systemctl" "$T/bin/needrestart" "$T/bin/pgrep"
# The script's clock is `date`, and it stands still: only tick() moves it on.
# "First seen" and the last good check's time must differ between runs, and two
# times of one run must be the same however slow the machine is.
# A call naming its own time (-d, -r) is passed through as it is.
REAL_DATE="$(command -v date)"
CLOCK_START="$("$REAL_DATE" +%s)"
echo 0 > "$STUB/clock_offset"
cat > "$T/bin/date" <<EOF2
#!/bin/bash
for a in "\$@"; do case "\$a" in -d|-d*|--date*|-r|--reference*) exec "$REAL_DATE" "\$@" ;; esac; done
exec "$REAL_DATE" -d "@\$(( $CLOCK_START + \$(cat "$STUB/clock_offset") ))" "\$@"
EOF2
chmod 755 "$T/bin/date"
tick() { echo $(( $(cat "$STUB/clock_offset") + 1 )) > "$STUB/clock_offset"; }
export PATH="$T/bin:$PATH"

# The script runs from a tree of its own, beside stand-ins for the two scripts
# it starts: install_security_updates.sh (the at-once install records the call,
# prints an object, and takes the pending critical fixes, as a real run would)
# and site_refresh.sh.
mkdir -p "$T/tree/sysadmin_tools" "$T/tree/install_tools"
cp "$SCRIPT" "$T/tree/sysadmin_tools/"
printf '%s\n' '#!/bin/bash' 'echo "install_security_updates" >> "$STUB/calls"' \
    '[ -f "$STUB/install_fails" ] && { echo "{\"outcome\":\"failed\",\"reason\":\"x\"}"; exit 0; }' \
    'grep -v -E "^Inst (php|libssl|openssl|apache2|postgresql|libpq)" "$STUB/sim" > "$STUB/sim.n"; mv "$STUB/sim.n" "$STUB/sim"' \
    'echo "{\"outcome\":\"installed\",\"reason\":\"\",\"upgraded_count\":2}"' > "$T/tree/sysadmin_tools/install_security_updates.sh"
printf '%s\n' '#!/bin/bash' 'echo "site_refresh $*" >> "$STUB/calls"' > "$T/tree/install_tools/site_refresh.sh"
chmod -R go-w "$T/tree"
TS="$T/tree/sysadmin_tools/security_check.sh"
run() { bash "$TS" "$@" > "$T/out" 2>&1; echo $?; }
st() { sed -n "s/^$1=//p" "$R/var/lib/joinery/security-check/state"; }
pk() { st packages | tr ' ' '\n' | cut -d'|' -f1-4 | paste -sd ' '; }
cat > "$STUB/sim.all" <<'EOF'
NOTE: This is only a simulation!
Inst php8.3-fpm [8.3.6-0ubuntu0.24.04.12] (8.3.6-0ubuntu0.24.04.13 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64]) []
Inst tzdata [2026a-0ubuntu0.24.04] (2026c-0ubuntu0.24.04 Ubuntu:24.04/noble-updates [all])
Inst libdrm-amdgpu1 (2.4.125-1ubuntu0.1~24.04.2 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
Inst libfoo-security-dev [1.0] (1.1 Ubuntu:24.04/noble-updates [amd64])
Inst curl [8.5.0-2ubuntu10.6] (8.5.0-2ubuntu10.7 Ubuntu:24.04/noble-security [amd64])
Inst linux-image-6.8.0-90-generic (6.8.0-90.91 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
Inst linux-image-generic [6.8.0.88.89] (6.8.0.90.91 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
Inst libssl3t64 [3.0.13-0ubuntu3.5] (3.0.13-0ubuntu3.6 UbuntuESM:24.04/noble-infra-security [amd64])
Inst php8.4-cli [8.4.11-1+ubuntu24.04.1+deb.sury.org+1] (8.4.12-1+ubuntu24.04.1+deb.sury.org+1 LP-PPA-ondrej-php:24.04/noble [amd64])
Inst docker-ce [5:29.1.5-1~ubuntu.24.04~noble] (5:29.1.6-1~ubuntu.24.04~noble Docker CE:24.04/noble [amd64])
Conf php8.3-fpm (8.3.6-0ubuntu0.24.04.13 Ubuntu:24.04/noble-security [amd64])
EOF

echo "=== run: what a security run would take ==="
cp "$STUB/sim.all" "$STUB/sim"; touch "$STUB/install_fails"
chk "the first run: exit 0, the lists refreshed (there were none)" "$(run run)|$(grep -c 'update -qq -o DPkg::Lock::Timeout=0' "$STUB/calls")" "0|1"
chk "  a -security pocket counts (Ubuntu's and Pro's); -updates alone does not, nor a name holding the word; an outside repository not named does not" \
    "$(st pending)" "4"
chk "  each with installed and candidate; a package new to the machine is not a fix (an upgrade needs it: the kernel's is counted by linux-image-generic's, and one an fwupd from -updates needs is never installed by the nightly run)" \
    "$(pk)" "php8.3-fpm|8.3.6-0ubuntu0.24.04.12|8.3.6-0ubuntu0.24.04.13|1 curl|8.5.0-2ubuntu10.6|8.5.0-2ubuntu10.7|0 linux-image-generic|6.8.0.88.89|6.8.0.90.91|1 libssl3t64|3.0.13-0ubuntu3.5|3.0.13-0ubuntu3.6|1"
chk "  PHP, the kernel and OpenSSL are critical; curl is not" "$(st critical)" "3"
chk "  the check and the lists' time recorded" "$(st check)|$([ -n "$(st checked_ok_at)" ] && echo t)|$([ -n "$(st lists_at)" ] && echo t)" "ok|t|t"
FIRST_PHP="$(st packages | tr ' ' '\n' | grep '^php8.3-fpm|' | cut -d'|' -f5)"
chk "  each fix carries when it was first seen waiting" "$([ "$FIRST_PHP" = "$(st checked_at)" ] && echo t)" "t"
chk "critical fixes (PHP, OpenSSL) are installed at once; a failed install is recorded, and the check stands" \
    "$(grep -c '^install_security_updates$' "$STUB/calls")|$(st at_once_outcome)|$(st pending)" "1|failed|4"
printf '// x\nUnattended-Upgrade::Allowed-Origins {\n    "LP-PPA-ondrej-php:${distro_codename}";\n};\n' > "$R/etc/apt/apt.conf.d/51joinery-platform-repos"
: > "$STUB/calls"; tick
chk "an outside repository 51joinery-platform-repos names counts; fresh lists are not fetched again" \
    "$(run run)|$(st pending)|$(pk | tr ' ' '\n' | grep -c '^php8.4-cli|8.4.11-1+ubuntu24.04.1+deb.sury.org+1|8.4.12-1+ubuntu24.04.1+deb.sury.org+1|1$')|$(grep -c "^update -qq" "$STUB/calls")" "0|5|1|0"
chk "  a fix still waiting keeps the time it was first seen" "$(st packages | tr ' ' '\n' | grep '^php8.3-fpm|' | cut -d'|' -f5)" "$FIRST_PHP"
sed -i 's/0ubuntu0.24.04.13 Ubuntu/0ubuntu0.24.04.14 Ubuntu/' "$STUB/sim"; tick; run run > /dev/null
chk "  a new candidate version is a new fix, first seen now" "$([ "$(st packages | tr ' ' '\n' | grep '^php8.3-fpm|' | cut -d'|' -f5)" != "$FIRST_PHP" ] && echo new)" "new"
touch -d '2 hours ago' "$R/var/lib/apt/lists/"*; : > "$STUB/calls"
chk "lists unchanged on the mirror keep an old date: this check's own refresh time counts, nothing fetched again" \
    "$(run run)|$(grep -c "^update -qq" "$STUB/calls")" "0|0"
sed -i 's/^lists_at=.*/lists_at=2026-01-01T00:00:00Z/' "$R/var/lib/joinery/security-check/state"; touch "$STUB/update_fails"
chk "old lists that cannot be refreshed (another package run holds them): checked on the old lists, saying so" \
    "$(run run)|$(st check)|$(st lists_error)|$(st pending)" "0|ok|not every package list was refreshed: Could not get lock /var/lib/apt/lists/lock|5"
rm "$STUB/update_fails"; tick; run run > /dev/null
chk "  refreshed at the next look: nothing is said to fail any more" "$(st lists_error)|$(st lists_failing_since)|$([ "$(st lists_at)" = "$(st checked_at)" ] && echo now)" "||now"

LISTS_OK="$(st lists_at)"; echo all > "$STUB/unreachable"
echo $(( $(cat "$STUB/clock_offset") + 3600 )) > "$STUB/clock_offset"
chk "a mirror that does not answer is a refresh that failed, though apt by itself answers 0: the check runs on the old lists" \
    "$(run run)|$(st check)|$([ "$(st lists_at)" = "$LISTS_OK" ] && echo kept)|$([ "$(st lists_failing_since)" = "$(st checked_at)" ] && echo from_now)" "0|ok|kept|from_now"
chk "  it names the address that did not answer" "$(st lists_error)" \
    "not every package list was refreshed: Failed to fetch http://mirror.example/ubuntu/dists/noble-security/InRelease  Could not connect to mirror.example:80 (192.0.2.1). - connect (111: Connection refused)"
FAILING="$(st lists_failing_since)"; echo some > "$STUB/unreachable"; tick; run run > /dev/null; : > "$STUB/calls"; tick
chk "one of two mirrors down: the other's new files do not make the lists look fresh, and it is tried again at every look" \
    "$(run run)|$(grep -c '^update -qq' "$STUB/calls")|$([ "$(st lists_at)" = "$LISTS_OK" ] && echo kept)|$([ "$(st lists_failing_since)" = "$FAILING" ] && echo since_first)" "0|1|kept|since_first"
rm "$STUB/unreachable"; tick
chk "  back: the lists are fresh and nothing fails" "$(run run)|$([ "$(st lists_at)" = "$(st checked_at)" ] && echo now)|$(st lists_error)$(st lists_failing_since)" "0|now|"

OK_AT="$(st checked_ok_at)"; touch "$STUB/sim_fails"; tick
chk "a simulation that fails: recorded as failed, the last good check's time kept" "$(run run)|$(st check)|$(st checked_ok_at)" "1|failed|$OK_AT"
rm "$STUB/sim_fails" "$STUB/install_fails"; : > "$STUB/calls"
chk "an at-once install that works: the check is taken again after it, and only the kernel and the rest wait" \
    "$(run run)|$(grep -c '^install_security_updates$' "$STUB/calls")|$(st at_once_outcome)|$(pk | tr ' ' '\n' | cut -d'|' -f1 | paste -sd ' ')|$(st critical)" \
    "0|1|installed|curl linux-image-generic|1"
: > "$STUB/calls"
chk "  the kernel alone (a reboot is a person's): nothing installed at once" "$(run run)|$(grep -c '^install_security_updates$' "$STUB/calls")" "0|0"
printf 'NOTE: This is only a simulation!\n' > "$STUB/sim"
chk "nothing waiting: zero, and no packages" "$(run run)|$(st pending)|$(st critical)|$(st packages)" "0|0|0|"
printf 'Inst evil;$(reboot) [1] (2 Ubuntu:24.04/noble-security [amd64])\nInst a"b [1<x>] (2 Ubuntu:24.04/noble-security [amd64])\n' > "$STUB/sim"
chk "a name or version is kept to the characters Debian allows" "$(run run)|$(pk)" "0|evilreboot|1|2|0 ab|1x|2|0"
printf '%s\n' 'NOTE: This is only a simulation!' \
    'Inst postfix [3.10.6-4ubuntu2.2] (3.10.6-4ubuntu2.2+joinery1 Joinery-Fixes:resolute-joinery [amd64])' \
    'Inst postfix-pgsql [3.10.6-4ubuntu2.2] (3.10.6-4ubuntu2.2+joinery1 Joinery-Fixes:resolute-joinery [amd64])' \
    'Inst tzdata [2026a-0ubuntu0.26.04] (2026c-0ubuntu0.26.04 Ubuntu:26.04/resolute-updates [all])' > "$STUB/sim"
: > "$STUB/calls"
chk "our own build (Label Joinery-Fixes), Postfix included, is a security fix and critical whatever its name, with no drop-in naming it" \
    "$(run run)|$(st pending)|$(st critical)|$(pk)" \
    "0|2|2|postfix|3.10.6-4ubuntu2.2|3.10.6-4ubuntu2.2+joinery1|1 postfix-pgsql|3.10.6-4ubuntu2.2|3.10.6-4ubuntu2.2+joinery1|1"
chk "  and installed at once" "$(grep -c '^install_security_updates$' "$STUB/calls")" "1"
chk "status prints the state" "$(bash "$TS" status | grep -c '^pending=')" "1"
chk "a second run while one runs: says so, does nothing" \
    "$(exec 9>>"$R/run/joinery/security-check.lock"; flock 9; bash "$TS" run 2>&1 | grep -c 'under way')" "1"
mkdir -p "$R/etc/systemd/system" "$R/var/lib/joinery/site-refresh"; : > "$R/etc/systemd/system/joinery-site-refresh.service"
printf 'security_packages=curl tar\n' > "$R/var/lib/joinery/site-refresh/state"; : > "$STUB/calls"
chk "a container host whose refresh timer is off (its tree not root's alone): the base is not checked from it (reviewer2 G2)" \
    "$(run run)|$(grep -c '^site_refresh' "$STUB/calls")" "0|0"
touch "$STUB/timer_on"; : > "$STUB/calls"
chk "on a container host, the site containers' base is asked too; a base with no critical fix starts nothing" \
    "$(run run)|$(grep -c '^site_refresh check$' "$STUB/calls")|$(grep -c '^site_refresh start$' "$STUB/calls")" "0|1|0"
printf 'security_packages=curl php8.5-fpm libssl3t64\n' > "$R/var/lib/joinery/site-refresh/state"; : > "$STUB/calls"
chk "  a base waiting for a critical fix: the containers' replacement starts now" \
    "$(run run)|$(grep -c '^site_refresh start$' "$STUB/calls")|$([ -n "$(st at_once_refresh_at)" ] && echo t)" "0|1|t"
printf 'security_packages=curl\nsites_behind=sb:php8.5-common,libssl3t64\n' > "$R/var/lib/joinery/site-refresh/state"; : > "$STUB/calls"
chk "  a base waiting for nothing critical, but a site behind it on PHP (started after the cycle, B24): the replacement starts now" \
    "$(bash "$TS" run > "$T/b24out" 2>&1; echo $?)|$(grep -c '^site_refresh start$' "$STUB/calls")|$(grep -c 'lack a critical package the base has (sb:php8.5-common,libssl3t64)' "$T/b24out")" "0|1|1"
printf 'security_packages=curl\nsites_behind=\n' > "$R/var/lib/joinery/site-refresh/state"; : > "$STUB/calls"
chk "  no site behind and nothing critical: nothing starts" "$(run run)|$(grep -c '^site_refresh start$' "$STUB/calls")" "0|0"
rm -f "$R/etc/systemd/system/joinery-site-refresh.service" "$STUB/timer_on"; : > "$STUB/calls"
run run > /dev/null
chk "  and not elsewhere" "$(grep -c '^site_refresh' "$STUB/calls")" "0"

echo "=== Docker: its fixes count where housekeeping names it; a newer series is recorded apart ==="
# dpkg-query answers docker-ce from $STUB/docker_inst; apt-cache madison lists $STUB/docker_avail.
cat > "$T/bin/dpkg-query" <<'EOF2'
#!/bin/bash
[ -f "$STUB/docker_inst" ] || exit 1
printf 'ii |%s' "$(cat "$STUB/docker_inst")"
EOF2
cat > "$T/bin/apt-cache" <<'EOF2'
#!/bin/bash
[ "$1" = madison ] || exit 0
while read -r v; do printf ' docker-ce | %s | https://download.docker.com/linux/ubuntu resolute/stable amd64 Packages\n' "$v"; done < "$STUB/docker_avail"
EOF2
chmod 755 "$T/bin/dpkg-query" "$T/bin/apt-cache"
printf '%s\n' 'NOTE: This is only a simulation!' \
    'Inst docker-ce [5:29.10.1-1~ubuntu.26.04~resolute] (5:29.10.2-1~ubuntu.26.04~resolute Docker CE:resolute [amd64])' \
    'Inst containerd.io [2.4.2-4~ubuntu.26.04~resolute] (2.4.3-1~ubuntu.26.04~resolute Docker CE:resolute [amd64])' > "$STUB/sim"
printf '5:29.10.1-1~ubuntu.26.04~resolute\n' > "$STUB/docker_inst"
printf '%s\n' 5:29.11.0-1~ubuntu.26.04~resolute 5:29.10.2-1~ubuntu.26.04~resolute 5:29.10.1-1~ubuntu.26.04~resolute > "$STUB/docker_avail"
printf '// x\nUnattended-Upgrade::Allowed-Origins {\n    "LP-PPA-ondrej-php:${distro_codename}";\n};\n' > "$R/etc/apt/apt.conf.d/51joinery-platform-repos"
chk "Docker's repository not named: its packages are not fixes, and no series is recorded" "$(run run)|$(st pending)|$(st docker_series)" "0|0|"
printf '// x\nUnattended-Upgrade::Allowed-Origins {\n    "Docker:${distro_codename}";\n};\n' > "$R/etc/apt/apt.conf.d/51joinery-platform-repos"
chk "named (origin Docker, shown by its label Docker CE): the engine's patch and containerd's update are fixes, not critical" \
    "$(run run)|$(st pending)|$(st critical)|$(pk | tr ' ' '\n' | cut -d'|' -f1 | paste -sd ' ')" "0|2|0|docker-ce containerd.io"
DS="$(st docker_series)"
chk "  a newer series (29.11) than the one installed is recorded: installed, newest, first seen" \
    "$(cut -d'|' -f1-2 <<< "$DS")|$([ "$(cut -d'|' -f3 <<< "$DS")" = "$(st checked_at)" ] && echo t)" "5:29.10.1-1~ubuntu.26.04~resolute|5:29.11.0-1~ubuntu.26.04~resolute|t"
chk "  and the run says so" "$(grep -c 'Docker 5:29.11.0-1~ubuntu.26.04~resolute is out, a newer release series' "$T/out")" "1"
tick; run run > /dev/null
chk "  still out at the next look: it keeps the time it was first seen" "$(st docker_series)" "$DS"
printf '%s\n' 5:29.11.1-1~ubuntu.26.04~resolute 5:29.11.0-1~ubuntu.26.04~resolute > "$STUB/docker_avail"; tick; run run > /dev/null
chk "  a newer release of it: first seen now" "$([ "$(cut -d'|' -f3 <<< "$(st docker_series)")" != "$(cut -d'|' -f3 <<< "$DS")" ] && echo new)|$(cut -d'|' -f2 <<< "$(st docker_series)")" "new|5:29.11.1-1~ubuntu.26.04~resolute"
printf '%s\n' 5:29.10.2-1~ubuntu.26.04~resolute 5:29.10.1-1~ubuntu.26.04~resolute > "$STUB/docker_avail"
chk "only a patch of the installed series: nothing recorded" "$(run run)|$(st docker_series)" "0|"
printf '5:29.11.1-1~ubuntu.26.04~resolute\n' > "$STUB/docker_inst"
printf '%s\n' 5:29.11.1-1~ubuntu.26.04~resolute 5:29.10.2-1~ubuntu.26.04~resolute > "$STUB/docker_avail"
chk "an installed series newer than any listed: nothing recorded" "$(run run)|$(st docker_series)" "0|"
rm -f "$STUB/docker_inst" "$R/etc/apt/apt.conf.d/51joinery-platform-repos"

echo "=== the mail filter from its makers ==="
printf '%s\n' 'NOTE: This is only a simulation!' \
    'Inst rspamd [3.8.1-1.2ubuntu3] (4.3.5-1~177a18a~resolute Rspamd:rspamd.com [amd64])' > "$STUB/sim"
chk "their source not listed by the Mailbox plugin: not a fix" "$(run run)|$(st pending)" "0|0"
: > "$R/etc/apt/apt.conf.d/53joinery-rspamd"
chk "listed: a newer rspamd is a fix waiting, not critical" "$(run run)|$(st pending)|$(st critical)|$(pk)" \
    "0|1|0|rspamd|3.8.1-1.2ubuntu3|4.3.5-1~177a18a~resolute|0"
rm -f "$R/etc/apt/apt.conf.d/53joinery-rspamd"

echo "=== services left on replaced code ==="
printf 'NOTE: This is only a simulation!\n' > "$STUB/sim"
printf '%s\n' dbus.service networkd-dispatcher.service unattended-upgrades.service ssh.service > "$STUB/stale"; : > "$STUB/systemctl"
chk "networkd-dispatcher and unattended-upgrades are restarted; dbus and anything else are left to a reboot" \
    "$(run run)|$(grep '^restart ' "$STUB/systemctl" | paste -sd ' ')|$(grep -c '^security_check: restarted ' "$T/out")" \
    "0|restart networkd-dispatcher.service restart unattended-upgrades.service|2"
touch "$STUB/apt_busy"; : > "$STUB/systemctl"
chk "  never while a package run is under way (stopping unattended-upgrades would stop that run): said, left for the next hour" \
    "$(run run)|$(grep -c '^restart ' "$STUB/systemctl")|$(grep -c 'package run is under way' "$T/out")" "0|0|1"
rm -f "$STUB/apt_busy"; mkdir -p "$R/run"; touch "$R/run/.containerenv"; : > "$STUB/systemctl"
chk "  never in a container" "$(run run)|$(grep -c '^restart ' "$STUB/systemctl")" "0|0"
rm -f "$R/run/.containerenv" "$STUB/stale"; : > "$STUB/systemctl"
chk "  nothing stale: nothing restarted" "$(run run)|$(grep -c '^restart ' "$STUB/systemctl")" "0|0"

echo "=== install ==="
rm -rf "$R/etc/systemd" "$R/var/lib/joinery/security-check"; : > "$STUB/systemctl"; rm -f "$STUB/timer_on"
chk "install: the service and the timer written, enabled, and when recorded" \
    "$(bash "$TS" install > "$T/out" 2>&1; echo $?)|$(ls "$R/etc/systemd/system" | tr '\n' ' ')|$(grep -c 'enable --now joinery-security-check.timer' "$STUB/systemctl")|$(grep -c '^installed_at=' "$R/var/lib/joinery/security-check/state")" \
    "0|joinery-security-check.service joinery-security-check.timer |1|1"
chk "  the service's time limit is past the run's own bounds, so systemd never kills a package run part way (reviewer2 G1)" \
    "$(grep -c '^TimeoutStartSec=2h$' "$R/etc/systemd/system/joinery-security-check.service")" "1"
chk "  hourly, spread, caught up after a stop; the service runs this tree's script at low priority" \
    "$(grep -cE '^(OnCalendar=hourly|RandomizedDelaySec=15m|Persistent=true)$' "$R/etc/systemd/system/joinery-security-check.timer")|$(grep -c "^ExecStart=/bin/bash $TS run$" "$R/etc/systemd/system/joinery-security-check.service")|$(grep -c '^Nice=10$' "$R/etc/systemd/system/joinery-security-check.service")" "3|1|1"
chk "  the package fix runner yields the processor by weight and carries no nice value: glibc's own test of nice fails in a build started above nice 9 (dev 2026-12-12)" \
    "$(sed -n '/pfa_svc="\$(cat <<EOF/,/^EOF$/p' "$SCRIPT" | grep -cE '^CPUWeight=20$')|$(sed -n '/pfa_svc="\$(cat <<EOF/,/^EOF$/p' "$SCRIPT" | grep -c '^Nice=')" "1|0"
chk "  the package fix runner's service outlives a process of its build the kernel ends for memory, so the build records what failed (publishing box 2026-12-18)" \
    "$(sed -n '/pfa_svc="\$(cat <<EOF/,/^EOF$/p' "$SCRIPT" | grep -cE '^OOMPolicy=continue$')" "1"
chk "  and when the machine runs out of memory the kernel ends a process of the build before the site's own services" \
    "$(sed -n '/pfa_svc="\$(cat <<EOF/,/^EOF$/p' "$SCRIPT" | grep -cE '^OOMScoreAdjust=500$')" "1"
chk "  it also runs right after the nightly updates finish, so a fix they did not take is judged from a look after them (joinerydemo 2026-11-11)" \
    "$(grep -c '^WantedBy=apt-daily-upgrade.service$' "$R/etc/systemd/system/joinery-security-check.service")|$(grep -c '^After=.*apt-daily-upgrade.service' "$R/etc/systemd/system/joinery-security-check.service")|$(grep -c 'reenable joinery-security-check.service' "$STUB/systemctl")" "1|1|1"
: > "$STUB/systemctl"
chk "a second install: current, nothing reloaded" "$(bash "$TS" install)|$(grep -c daemon-reload "$STUB/systemctl")" "security_check: the hourly security check is current|0"
for f in install_tools/site_refresh.sh sysadmin_tools/install_security_updates.sh; do
    chmod g+w "$T/tree/$f"; touch "$STUB/timer_on"; : > "$STUB/systemctl"
    chk "a script it runs ($f) that another account can write: refused, and a timer already on is stopped" \
        "$(bash "$TS" install 2>&1 | grep -c "'s alone (owner")|$(grep -c 'disable --now joinery-security-check.timer' "$STUB/systemctl")" "1|1"
    chmod g-w "$T/tree/$f"
done
chk "outside a test, the owner is the one the host converger trusts (_tree_trust.sh), as for every installer" \
    "$(grep -c 'joinery_tree_owner_record' "$ROOT/maintenance_scripts/sysadmin_tools/security_check.sh")|$(grep -c 'joinery_tree_owner_record' "$ROOT/maintenance_scripts/install_tools/site_refresh.sh")" "1|1"
chk "an argument it does not know: refused" "$(bash "$TS" now > /dev/null 2>&1; echo $?)" "2"

echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
