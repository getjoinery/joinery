#!/bin/bash
# @joinery-test
# name: parser_jail
# tier: safe
# env: any
# needs: [parser-jail]
# timeout: 120
# covers: [maintenance_scripts/install_tools/install_parser_jail.sh, maintenance_scripts/install_tools/joinery_jail/bin/*, public_html/includes/DocumentText.php, public_html/includes/SandboxParserInterface.php, public_html/utils/extract_document_text.php, public_html/tests/fixtures/documents/JailProbeParser.php, public_html/tests/fixtures/pdf/pdf_fixtures.php]
#
# The parser jail from the outside (specs/parser_jail.md). Runs only where the
# launcher is installed (needs: parser-jail); tests/unit/document_text_test.php
# proves the same fence from inside the extraction subprocess. Each check here
# is one thing the launcher promises the command cannot do: be anyone but the
# jail user, write the tree, keep running past the deadline, or grow past the
# address space it was given.

set -u
LAUNCHER=/usr/local/sbin/joinery-jail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

echo "== the launcher is installed the way the installer leaves it =="
chk "launcher exists" "$(test -f "$LAUNCHER" && echo yes)" "yes"
chk "owned by root" "$(stat -c %U "$LAUNCHER")" "root"
chk "setuid" "$(stat -c %a "$LAUNCHER")" "4755"
chk "the jail user exists" "$(id -u joinery-jail >/dev/null 2>&1 && echo yes)" "yes"
JAIL_UID="$(id -u joinery-jail)"

echo "== the command runs as the jail user with nothing extra =="
chk "uid is the jail user" "$("$LAUNCHER" -- /usr/bin/id -u)" "$JAIL_UID"
chk "no supplementary groups" "$("$LAUNCHER" -- /usr/bin/id -G | wc -w)" "1"
chk "environment is scrubbed" "$(SECRET=x "$LAUNCHER" -- /usr/bin/env | grep -c '^SECRET=')" "0"
chk "stdin reaches the command" "$(printf 'hello' | "$LAUNCHER" -- /bin/cat)" "hello"
chk "exit code passes through" "$("$LAUNCHER" -- /bin/sh -c 'exit 7'; echo $?)" "7"
# A descriptor the caller left open (a web worker's file, session or socket)
# stays outside the fence, and keeping it out leaves the launcher running.
chk "an inherited descriptor does not reach the command" \
    "$("$LAUNCHER" -- /usr/bin/php -r 'echo @fopen("php://fd/9", "r") ? "leaked" : "kept out";' 9</etc/hostname)" "kept out"

echo "== what the command cannot do =="
# No box has a world-writable tree any more, the developer's included
# (specs/read_only_tree.md), so this is a hard check on every machine. It used
# to warn and pass on a 777 tree.
probe="$ROOT/jail_gate_probe_$$"
TREE_WRITE_EXPECT="nowrite"
"$LAUNCHER" -- /usr/bin/touch "$probe" 2>/dev/null
chk "cannot write the code tree" "$(test -e "$probe" && echo wrote || echo refused)" "refused"
rm -f "$probe"
chk "cannot fork (a shell running two commands)" \
    "$("$LAUNCHER" -- /bin/sh -c '/bin/true; /bin/true' >/dev/null 2>&1 && echo forked || echo refused)" "refused"
chk "cannot open a socket" \
    "$("$LAUNCHER" -- /usr/bin/php -r 'exit(@stream_socket_client("udp://127.0.0.1:9", $e, $s, 1) ? 1 : 0);' && echo refused || echo opened)" "refused"
chk "cannot change user" \
    "$("$LAUNCHER" -- /usr/bin/php -n -d extension=posix -r 'exit(function_exists("posix_setuid") && !@posix_setuid(0) ? 0 : 1);' && echo refused || echo changed)" "refused"

if grep -aq 'JOINERY_JAIL_INTERFACE=2' "$LAUNCHER"; then
    # The allowlist fence (specs/sandboxed_php_plugins.md design 2). Every row
    # of the design's tables also runs from inside, as real PHP making raw
    # system calls, in the launcher's own Go tests (joinery_jail/jail_fence_test.go);
    # these are the ones that need the installed, setuid binary.
    echo "== the allowlist fence =="
    CONFIG="$(cd "$ROOT/.." && pwd)/config/Globalvars_site.php"
    chk "cannot read the site config, even by an open" \
        "$("$LAUNCHER" -- /bin/cat "$CONFIG" >/dev/null 2>&1 && echo read || echo refused)" "refused"
    chk "cannot read /etc/passwd" \
        "$("$LAUNCHER" -- /bin/cat /etc/passwd >/dev/null 2>&1 && echo read || echo refused)" "refused"
    chk "cannot write /dev/shm without a run folder" \
        "$("$LAUNCHER" -- /usr/bin/php -n -r 'exit(@file_put_contents("/dev/shm/jj_gate_" . getmypid(), "x") === false ? 0 : 1);' && echo refused || echo wrote)" "refused"
    run_folder="$("$LAUNCHER" --scratch=1048576 -- /usr/bin/php -n -r '$t = getenv("TMPDIR"); echo file_put_contents("$t/a", "x") === 1 ? $t : "no";')"
    chk "a run folder of its own is writable" "${run_folder:0:26}" "/dev/shm/joinery-jail-run."
    chk "and is gone when the run ends" "$(test -e "$run_folder" && echo left || echo gone)" "gone"
    chk "a run folder over its cap is killed, and says why" \
        "$("$LAUNCHER" --scratch=1048576 -- /usr/bin/php -n -r '$t = getenv("TMPDIR"); for ($i = 0; $i < 8; $i++) { file_put_contents("$t/f$i", str_repeat("x", 1000000)); } usleep(400000); echo "lived";' 2>&1 | grep -c 'passed its cap')" "1"
    # reviewer2 D1: bytes the folder's sum cannot see. An open file unlinked
    # and written on, or an O_TMPFILE file, would hold memory past the cap.
    chk "a run cannot unlink a file in its folder" \
        "$("$LAUNCHER" --scratch=1048576 -- /usr/bin/php -n -r '$p = getenv("TMPDIR") . "/a"; file_put_contents($p, "x"); echo @unlink($p) ? "unlinked" : "refused";')" "refused"
    chk "a run cannot make an unnamed O_TMPFILE file" \
        "$("$LAUNCHER" --scratch=1048576 -- /usr/bin/python3 -I -c 'import os; os.open(os.environ["TMPDIR"], os.O_TMPFILE | os.O_RDWR)' >/dev/null 2>&1 && echo made || echo refused)" "refused"
    # reviewer2 D2: setting the stage marker yourself skips the supervisor,
    # its deadline and its cap, and named any live run's folder. Run as root the launcher passes its
    # uid check and is refused for having no supervisor; run as anyone else, for not being the launcher.
    chk "stage 2 cannot be entered from outside" \
        "$(JOINERY_JAIL_STAGE=2 JOINERY_JAIL_SCRATCH=/dev/shm/joinery-jail-run.x "$LAUNCHER" --scratch=1024 -- /usr/bin/id -u 2>&1 | grep -cE 'started by the launcher itself|the supervisor is gone')" "1"
    # reviewer2 D3: root opens the command; nothing about a root-only file
    # leaks, and a FIFO cannot hang the root child.
    chk "a root-only file named as the command says only 'not runnable'" \
        "$("$LAUNCHER" -- /etc/shadow 2>&1)" "joinery-jail: not a runnable program: /etc/shadow"
    chk "a missing root-only path says the same" \
        "$("$LAUNCHER" -- /root/nonexistent 2>&1)" "joinery-jail: not a runnable program: /root/nonexistent"
    fifo="/tmp/jj_gate_fifo_$$"; mkfifo "$fifo"
    # A launcher with the bug blocks a ROOT child in open(), which no timeout
    # here may kill; opening the far end releases it, so the gate never hangs.
    # The far end is opened by a writer that waits (up to 6 s) for a reader:
    # a stuck launcher is one, and is let go at once. Stopped after the check,
    # it never reopens the path once the FIFO is gone.
    timeout 6 sh -c ': > "$1"' _ "$fifo" 2>/dev/null &
    releaser=$!
    chk "a FIFO as the command is refused at once" \
        "$(timeout 5 "$LAUNCHER" --timeout=2 -- "$fifo" >/dev/null 2>&1; echo $?)" "125"
    kill "$releaser" 2>/dev/null; wait "$releaser" 2>/dev/null
    rm -f "$fifo"
    chk "--user refuses a name that is not a plugin user" \
        "$("$LAUNCHER" --user=root -- /usr/bin/id -u >/dev/null 2>&1; echo $?)" "125"
    chk "--user refuses a plugin with no user yet" \
        "$("$LAUNCHER" --user=jpx-nosuchplugin -- /usr/bin/id -u 2>&1 | grep -c 'being set up')" "1"
    chk "a plugin run gets no scratch folder" \
        "$("$LAUNCHER" --user=jpx-nosuchplugin --scratch=1024 -- /usr/bin/id -u >/dev/null 2>&1; echo $?)" "125"
    chk "a grant through a link is refused" \
        "$(ln -sfn "$(dirname "$CONFIG")" "/tmp/jj_gate_link_$$"; "$LAUNCHER" --read="/tmp/jj_gate_link_$$" -- /usr/bin/id -u >/dev/null 2>&1; echo $?; rm -f "/tmp/jj_gate_link_$$")" "125"
else
    echo "  NOTE: the installed launcher is the deny-list one; the allowlist rows run once install_parser_jail.sh installs the new binary"
fi

if grep -aq 'JOINERY_JAIL_FEATURES=[a-z,-]*stdin-file' "$LAUNCHER"; then
    # --stdin-file (launcher 2.2.0, specs/pdf_writer.md C2): a program that
    # reads a file and not its standard input finds the caller's bytes in a
    # file of the run's own. The supervisor killed mid-copy is the launcher's
    # own test (go test, TestKilledSupervisorKillsTheCopy): nobody but root
    # can signal the supervisor here.
    echo "== input as a file =="
    GATE_TMP="$(mktemp -d)"
    head -c 300000 /dev/urandom > "$GATE_TMP/in"
    want="$(sha256sum "$GATE_TMP/in" | cut -d' ' -f1)"
    chk "the program reads the caller's bytes from a 0600 file of the jail user's, and nothing on stdin" \
        "$("$LAUNCHER" --scratch=1048576 --stdin-file=1 -- /usr/bin/php -n -r 'echo hash_file("sha256", $argv[1]), ":", fileowner($argv[1]), ":", decoct(fileperms($argv[1]) & 0777), ":", strlen((string)stream_get_contents(STDIN)), ":", basename($argv[1]);' '{stdin-file}' < "$GATE_TMP/in")" \
        "$want:$JAIL_UID:600:0:input"
    before="$(ls -d /dev/shm/joinery-jail-run.* 2>/dev/null | sort)"
    out="$(head -c 1048577 /dev/zero | "$LAUNCHER" --scratch=1048576 --stdin-file=1 -- /usr/bin/php -n -r 'echo "ran";' '{stdin-file}' 2>/dev/null; echo ":$?")"
    chk "one byte over the folder's limit is refused and the program never runs" "$out" ":125"
    chk "exactly at the limit runs" \
        "$(head -c 1048576 /dev/zero | "$LAUNCHER" --scratch=1048576 --stdin-file=1 -- /usr/bin/php -n -r 'echo filesize($argv[1]);' '{stdin-file}' 2>/dev/null)" "1048576"
    # The refused run's folder is removed. Other runs come and go on a busy
    # box, so wait for every folder that appeared since to be gone.
    left="yes"
    for _ in $(seq 1 50); do
        left="$(ls -d /dev/shm/joinery-jail-run.* 2>/dev/null | grep -vxFf <(printf '%s\n' "$before") | grep -c .)"
        [ "$left" = "0" ] && break
        sleep 0.5
    done
    chk "a refused run leaves no folder behind" "$left" "0"
    chk "--stdin-file without a run folder is refused" \
        "$(printf x | "$LAUNCHER" --stdin-file=1 -- /bin/cat '{stdin-file}' 2>&1 | grep -c 'needs --scratch')" "1"
    chk "--stdin-file with nowhere to put the path is refused" \
        "$(printf x | "$LAUNCHER" --scratch=1048576 --stdin-file=1 -- /bin/cat 'x{stdin-file}' 2>&1 | grep -c 'needs an argument that is exactly')" "1"
    chk "a plugin run cannot have one" \
        "$(printf x | "$LAUNCHER" --user=jpx-nosuchplugin --scratch=1048576 --stdin-file=1 -- /bin/cat '{stdin-file}' >/dev/null 2>&1; echo $?)" "125"
    if [ -x /usr/bin/qpdf ]; then
        # Ubuntu confines qpdf with AppArmor to *.pdf in a few places, none of
        # them /dev/shm, and the profile applies inside the fence. The
        # installer's block in /etc/apparmor.d/local/qpdf allows the run's
        # input file (specs/pdf_writer.md B15); without it this is exit 2.
        chk "qpdf reads the run's input file (the AppArmor addition is in force where AppArmor confines qpdf)" \
            "$(cd "$ROOT" && php -r 'require "tests/fixtures/pdf/pdf_fixtures.php"; echo pdffix_simple("gate");' | "$LAUNCHER" --scratch=67108864 --stdin-file=1 --read=/usr/bin/qpdf -- /usr/bin/qpdf --check '{stdin-file}' >/dev/null 2>&1; echo $?)" "0"
    else
        echo "  NOTE: qpdf is not installed; its row runs once it is"
    fi
    rm -f "$GATE_TMP/in"; rmdir "$GATE_TMP"
else
    echo "  NOTE: the installed launcher has no --stdin-file; its rows run once install_parser_jail.sh installs launcher 2.2.0"
fi

if grep -aq 'JOINERY_JAIL_FEATURES=[a-z,-]*socket' "$LAUNCHER" && command -v setpriv >/dev/null 2>&1; then
    # The second entrance (launcher 2.3.0, specs/php_service_sandbox.md Piece 2):
    # a caller the kernel forbids new privileges gets nothing from the setuid
    # bit, and its launcher hands the run to the launcher's daemon. setpriv
    # makes this shell such a caller. The daemon serves the web user and root
    # alone, so who runs this gate decides which rows can run; the launcher's
    # own tests (go test) and the spec's live checks cover the rest.
    echo "== the socket entrance =="
    NNP="setpriv --no-new-privs"
    SOCK=/run/joinery-jail/launch.sock
    # Never asked as root: root's request is the real thing.
    if [ "$(id -u)" != 0 ]; then
        chk "only root starts the daemon" "$("$LAUNCHER" --daemon --peer=www-data 2>&1 | grep -c 'started by root')" "1"
        chk "only the daemon starts a serving process" "$("$LAUNCHER" --serve 2>&1 | grep -c "started by the launcher's daemon")" "1"
    fi
    if [ ! -S "$SOCK" ] && [ "$(id -u)" != 0 ]; then
        chk "with no daemon the launcher refuses and says why" \
            "$($NNP "$LAUNCHER" --timeout=5 -- /usr/bin/id -u 2>&1 | grep -c 'daemon does not answer')" "1"
        echo "  NOTE: the launcher's daemon is not running here; its rows run where it is (a systemd host after install_parser_jail.sh)"
    elif [ "$(id -u)" = 0 ]; then
        # Root is root with or without the setuid bit, so it never takes this entrance.
        echo "  NOTE: run as root, which always uses the direct entrance; the socket's rows run as the web user"
    elif [ "$(id -un)" = "www-data" ]; then
        chk "the socket is root's, open to the web user's group alone" "$(stat -c '%U %a' "$SOCK")" "root 660"
        chk "a caller that may not gain privileges runs as the jail user" "$($NNP "$LAUNCHER" --timeout=5 -- /usr/bin/id -u 2>&1)" "$JAIL_UID"
        chk "its exit code and input pass through" "$(printf 'hello' | $NNP "$LAUNCHER" --timeout=5 -- /bin/cat; $NNP "$LAUNCHER" --timeout=5 -- /bin/sh -c 'exit 7'; echo ":$?")" "hello:7"
        start=$(date +%s)
        $NNP "$LAUNCHER" --timeout=1 -- /bin/sleep 10 >/dev/null 2>&1; code=$?
        chk "its deadline exits 124, promptly" "$code:$(( $(date +%s) - start < 5 ))" "124:1"
        mine="$(mktemp -d)"; cp /usr/bin/qpdf "$mine/prog" 2>/dev/null || cp /usr/bin/php "$mine/prog"; chmod 755 "$mine" "$mine/prog"
        chk "a program the caller wrote is not runnable through the socket" \
            "$($NNP "$LAUNCHER" --timeout=5 -- "$mine/prog" --version 2>&1 | grep -c 'not a runnable program')" "1"
        rm -rf "$mine"
        chk "a read outside the listed folders is refused" \
            "$($NNP "$LAUNCHER" --timeout=5 --read=/etc/hostname -- /bin/cat /etc/hostname >/dev/null 2>&1; echo $?)" "125"
    else
        chk "the daemon refuses a caller that is not the web user" \
            "$($NNP "$LAUNCHER" --timeout=5 -- /usr/bin/id -u >/dev/null 2>&1; echo $?)" "125"
    fi
else
    echo "  NOTE: the installed launcher has no socket entrance; its rows run once install_parser_jail.sh installs launcher 2.3.0"
fi

echo "== limits the kernel enforces =="
start=$(date +%s)
"$LAUNCHER" --timeout=1 -- /bin/sleep 10 >/dev/null 2>&1; code=$?
chk "deadline exits 124" "$code" "124"
chk "and does so promptly" "$(( $(date +%s) - start < 5 ))" "1"
"$LAUNCHER" --rlimit-as=268435456 -- /usr/bin/php -d memory_limit=-1 -r '$a = str_repeat("x", 400 * 1024 * 1024); echo strlen($a);' >/dev/null 2>&1; code=$?
chk "address space is capped (a 400 MB allocation under a 256 MB ceiling fails)" "$( [ "$code" -ne 0 ] && echo capped || echo grew )" "capped"

echo "== the extractor works inside the fence =="
cd "$ROOT" || exit 1
out="$(php -r 'require "includes/PathHelper.php"; $r = DocumentText::extractBytes("plain words", "text/plain"); echo $r["status"], ":", $r["text"];')"
chk "a document extracts through the jail" "$out" "ok:plain words"
out="$(php -r 'require "includes/PathHelper.php"; require "tests/fixtures/documents/JailProbeParser.php"; $r = DocumentText::parseWith("JailProbeParser", "x"); $j = json_decode($r["text"], true); echo (int)$j["uid"], ":", $j["socket"] ? "socket" : "nosocket", ":", $j["fork"] ? "fork" : "nofork", ":", $j["wrote_tree"] ? "wrote" : "nowrite", ":", $j["staged_mode"], ":", $j["config_readable"] ? "config" : "noconfig";')"
chk "a parser class runs as the jail user, without socket or fork, staging 0600, and cannot write the tree" \
    "${out%:*}" "$JAIL_UID:nosocket:nofork:$TREE_WRITE_EXPECT:0600"
# config/Globalvars_site.php is root:www-data 0640 on every box now, and the
# jail user is in neither. A parser that can read the site config can read the
# database password (specs/read_only_tree.md B15). This used to warn.
chk "the jail user cannot read the site config" "${out##*:}" "noconfig"

echo
echo "parser_jail gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
