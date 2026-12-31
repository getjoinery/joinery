#!/usr/bin/env bash
# @joinery-test
# name: office_editor_update
# tier: safe
# env: any
# needs: []
# timeout: 60
# covers: [public_html/plugins/office_editor/provisioning/install_office_editor.sh]
#
# The document editor takes newer versions by itself (take_newer_version() in
# install_office_editor.sh). The function runs here as the installer has it, in
# a scratch folder, with stand-ins for apt, dpkg and systemctl; the check on the
# new package's configuration is the installer's own.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALLER="${OFFICE_EDITOR_INSTALLER:-${HERE}/../provisioning/install_office_editor.sh}"
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
PASS=0; FAIL=0
check() { if [[ "$1" == "0" ]]; then PASS=$((PASS+1)); echo "  PASS: $2"; else FAIL=$((FAIL+1)); echo "  FAIL: $2${3:+ ($3)}"; fi; }

mkdir -p "$T/bin" "$T/pkg/etc/coolwsd" "$T/pkg/lib/systemd/system"
# The functions, lifted whole.
{
    sed -n '/^write_editor_config() {/,/^}$/p' "$INSTALLER"
    sed -n '/^packaged_exec() {/,/^}$/p' "$INSTALLER"
    sed -n '/^read_package_list() {/,/^}$/p' "$INSTALLER"
    sed -n '/^hold_update() {/,/^}$/p' "$INSTALLER"
    sed -n '/^take_newer_version() {/,/^}$/p' "$INSTALLER"
} > "$T/functions.sh"
[[ "$(grep -c '^[a-z_]*() {' "$T/functions.sh")" == 5 ]]; check $? "the installer's five functions are found"
bash -n "$T/functions.sh"; check $? "and read as a script"

cat > "$T/good.xml" <<XML
<config><net><listen>any</listen><proto>all</proto><lok_allow><host>x</host></lok_allow><post_allow><host>x</host></post_allow></net>
<ssl><enable>true</enable><termination>false</termination></ssl><num_prespawn_children>4</num_prespawn_children><home_mode><enable>false</enable></home_mode>
<admin_console><enable>true</enable></admin_console><security><enable_metrics_unauthenticated>false</enable_metrics_unauthenticated></security>
<logging><level>trace</level><level_startup>trace</level_startup></logging>
<storage><wopi><alias_groups mode="first"><group><host allow="true">https://x</host></group></alias_groups></wopi></storage></config>
XML
echo 'ExecStart=/usr/bin/coolwsd --version --o:sys_template_path=/opt/cool/systemplate' > "$T/good.service"

# Stand-ins. Each writes down what it was asked.
cat > "$T/bin/apt-get" <<'S'
#!/bin/bash
echo "apt-get $*" >> "$T/asked"
case " $* " in
    *" update "*) [[ ! -e "$T/no_list" ]] ;;
    *" download "*) [[ ! -e "$T/no_download" ]] && : > ./coolwsd_new_amd64.deb ;;
    *" --download-only "*) [[ -e "$T/opened_meanwhile" ]] && : > "$T/active"; [[ ! -e "$T/no_download2" ]] ;;
    *" install "*) [[ -e "$T/no_install" ]] && exit 100; cp "$T/candidate" "$T/installed" ;;
esac
S
cat > "$T/bin/apt-cache" <<'S'
#!/bin/bash
printf 'coolwsd:\n  Installed: %s\n  Candidate: %s\n' "$(cat "$T/installed")" "$(cat "$T/candidate")"
[[ ! -e "$T/no_policy" ]] || exit 100
S
cat > "$T/bin/dpkg-query" <<'S'
#!/bin/bash
case " $* " in
    *" collaboraoffice"*) printf 'installed collaboraoffice\ninstalled collaboraofficebasis-core\nnot-installed collaboraofficebasis-en-xx\n' ;;
    *) cat "$T/installed" ;;
esac
S
printf '#!/bin/bash\n[[ "$3" == gt ]] && [[ "$2" != "$4" ]] && [[ "$(printf "%%s\\n%%s\\n" "$2" "$4" | sort -V | tail -n1)" == "$2" ]]\n' > "$T/bin/dpkg"
printf '#!/bin/bash\nmkdir -p "$3" && cp -r "$T/pkg/." "$3/"\n' > "$T/bin/dpkg-deb"
cat > "$T/bin/systemctl" <<'S'
#!/bin/bash
echo "systemctl $*" >> "$T/asked"
[[ "$1" == is-active ]] && { [[ -e "$T/active" ]]; exit; }
exit 0
S
chmod 755 "$T"/bin/*
export T PATH="$T/bin:$PATH"

run() {   # one run of the installer's step; prints what it says and FRESH_INSTALL
    : > "$T/asked"
    STATE_DIR="$T/state" SOURCES="$T/x.sources" PHP_BIN="$(command -v php)" bash -c '
        set -euo pipefail
        UPDATE_LOOKED="${STATE_DIR}/update-looked"; UPDATE_HELD="${STATE_DIR}/update-held"; START_WATCH=watch.path
        say() { echo "office editor: $*"; }
        . "$T/functions.sh"
        take_newer_version
        echo "fresh=${FRESH_INSTALL:-0}"' 2>&1
}
fresh() {   # a server at 1.0 with 1.1 on offer
    rm -rf "${T:?}/state" "$T"/no_* "$T/active" "$T/opened_meanwhile"
    echo 1.0 > "$T/installed"; echo 1.1 > "$T/candidate"
    cp "$T/good.xml" "$T/pkg/etc/coolwsd/coolwsd.xml"; cp "$T/good.service" "$T/pkg/lib/systemd/system/coolwsd.service"
}
installs() { grep -c -- '--force-confnew' "$T/asked"; }
held() { sed -n 2p "$T/state/update-held" 2>/dev/null; }

echo; echo "== a newer version is taken =="
fresh; out="$(run)"
[[ "$(cat "$T/installed")" == 1.1 && "$out" == *"updated from version 1.0 to 1.1"* && "$out" == *"fresh=1"* && ! -e "$T/state/update-held" ]]; check $? "installed, said, and the editor it starts is stopped again" "$out"
[[ "$(grep -n 'stop watch.path' "$T/asked" | cut -d: -f1)" -gt "$(grep -n -- '--download-only' "$T/asked" | cut -d: -f1)" ]]; check $? "the start watch goes off after the download, not before"
echo 1.2 > "$T/candidate"; out="$(run)"
[[ "$(cat "$T/installed")" == 1.1 && ! -s "$T/asked" ]]; check $? "a second run the same day asks nothing" "$(cat "$T/asked")"
touch -d '21 hours ago' "$T/state/update-looked"; run >/dev/null
[[ "$(cat "$T/installed")" == 1.2 ]]; check $? "the next day's run takes the next one"
fresh; run >/dev/null
[[ "$(grep -c 'coolwsd=1.1 collaboraoffice collaboraofficebasis-core$' "$T/asked")" == 2 ]]; check $? "the version looked into, and the engine's installed packages with it, both fetched and installed" "$(grep install "$T/asked")"
grep -q 'update .*APT::Update::Error-Mode=any' "$T/asked"; check $? "apt is told to answer a list it cannot read or trust as a failure"

echo; echo "== nothing to take =="
fresh; echo 1.0 > "$T/candidate"; out="$(run)"; [[ "$out" == "fresh=0" && "$(installs)" == 0 ]]; check $? "the same version: nothing said, nothing installed" "$out"
fresh; echo 0.9 > "$T/candidate"; out="$(run)"; [[ "$out" == "fresh=0" && "$(installs)" == 0 ]]; check $? "an older one is never taken" "$out"
fresh; echo '(none)' > "$T/candidate"; out="$(run)"; [[ "$out" == "fresh=0" && "$(installs)" == 0 ]]; check $? "no version on offer" "$out"
fresh; : > "$T/no_policy"; out="$(run)"; [[ "$out" == "fresh=0" && "$(installs)" == 0 ]]; check $? "apt cannot say which version is on offer: the run goes on" "$out"
fresh; : > "$T/no_list"; out="$(run)"; [[ "$(held)" == *"package list could not be read, or is signed by a key"* && "$out" == *"fresh=0" && "$(installs)" == 0 && ! -e "$T/state/update-looked" ]]; check $? "the list cannot be read: said, and the next run tries again" "$out"

echo; echo "== a document is open =="
fresh; : > "$T/active"; out="$(run)"; [[ "$(held)" == *"1.1 waits for a time when nobody has a document open" && "$(cat "$T/installed")" == 1.0 && "$(grep -c 'download\|install \|systemctl stop' "$T/asked")" == 0 && ! -e "$T/state/update-looked" ]]; check $? "the editor is running: nothing fetched, nothing stopped, and the wait is written down" "$(cat "$T/asked")"
rm "$T/active"; run >/dev/null; [[ "$(cat "$T/installed")" == 1.1 && ! -e "$T/state/update-held" ]]; check $? "closed again: the next run takes it, the same day"
fresh; : > "$T/active"; echo 1.0 > "$T/candidate"; out="$(run)"; [[ "$out" == "fresh=0" && ! -e "$T/state/update-held" ]]; check $? "running, with nothing newer: nothing to wait for" "$out"
fresh; : > "$T/opened_meanwhile"; out="$(run)"; [[ "$(held)" == *"nobody has a document open" && "$(cat "$T/installed")" == 1.0 && "$(installs)" == 0 && ! -e "$T/state/update-looked" ]]; check $? "opened during the download: left alone, and tried again at the next run" "$out"
[[ "$(grep 'systemctl st[ao]' "$T/asked" | tail -n 1)" == "systemctl start watch.path" ]]; check $? "with the start watch back on" "$(cat "$T/asked")"

echo; echo "== the installer ends early =="
fresh; mkdir -p "$T/state/update-held"; : > "$T/no_install"; out="$(run)"
[[ "$out" != *fresh=* && "$(tail -n 1 "$T/asked")" == "systemctl start watch.path" ]]; check $? "the install fails and its reason cannot be written: the start watch comes back" "$out / $(tail -n 1 "$T/asked")"

echo; echo "== a version that does not fit is left alone =="
fresh; sed -i 's/home_mode/house_mode/g' "$T/pkg/etc/coolwsd/coolwsd.xml"; out="$(run)"
[[ "$(cat "$T/installed")" == 1.0 && "$(installs)" == 0 && "$(held)" == *"stays at version 1.0"*"no single /config/home_mode/enable"* && "$out" == *"fresh=0" ]]; check $? "a setting is missing from its configuration" "$(held)"
fresh; echo 'ExecStart=/usr/bin/other' > "$T/pkg/lib/systemd/system/coolwsd.service"; run >/dev/null
[[ "$(cat "$T/installed")" == 1.0 && "$(held)" == *"service unit has no command line"* ]]; check $? "its service unit is another" "$(held)"
fresh; rm "$T/pkg/etc/coolwsd/coolwsd.xml"; run >/dev/null; [[ "$(cat "$T/installed")" == 1.0 && "$(held)" == *"could not be read"* ]]; check $? "it has no configuration" "$(held)"
fresh; : > "$T/no_download"; run >/dev/null; [[ "$(cat "$T/installed")" == 1.0 && "$(held)" == *"could not be downloaded"* ]]; check $? "it could not be downloaded" "$(held)"
fresh; : > "$T/no_install"; out="$(run)"; [[ "$(held)" == *"1.1 could not be installed over 1.0"* && "$out" == *"fresh=1" ]]; check $? "apt could not install it: said, and the run goes on" "$out"

echo; echo "== how long it has been held back =="
fresh; mkdir -p "$T/state"; printf '2026-01-02\nolder reason\n' > "$T/state/update-held"; : > "$T/no_download"; run >/dev/null
[[ "$(sed -n 1p "$T/state/update-held")" == 2026-01-02 && "$(held)" == *"could not be downloaded"* ]]; check $? "the first day stays, the reason is today's" "$(cat "$T/state/update-held")"
rm "$T/no_download"; touch -d '21 hours ago' "$T/state/update-looked"; run >/dev/null
[[ ! -e "$T/state/update-held" && "$(cat "$T/installed")" == 1.1 ]]; check $? "taken at last: the mark goes"
health() { php -r 'class ProvisioningCheckFailed extends Exception {} require $argv[1]; try { OfficeEditorHealth::checkCurrent($argv[2]); echo "fine"; } catch (ProvisioningCheckFailed $e) { echo $e->getMessage(); }' "${HERE}/../includes/OfficeEditorHealth.php" "$1"; }
[[ "$(health "$T/none")" == fine ]]; check $? "no mark: the health check passes"
printf '%s\nheld for a reason\n' "$(date -u -d '3 days ago' +%F)" > "$T/m"; [[ "$(health "$T/m")" == fine ]]; check $? "three days: not said yet"
printf '%s\nheld for a reason\n' "$(date -u -d '8 days ago' +%F)" > "$T/m"; [[ "$(health "$T/m")" == "held for a reason. This has been so since "* ]]; check $? "eight days: the reason, and since when" "$(health "$T/m")"

echo; echo "================================"
echo "office_editor_update [safe]"
echo "PASSED: ${PASS}   FAILED: ${FAIL}   ($((PASS+FAIL)) checks)"
[[ "$FAIL" == 0 ]]
