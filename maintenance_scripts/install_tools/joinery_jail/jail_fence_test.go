package main

// The fence applied for real, by an ordinary user: Landlock and the seccomp
// allowlist need no privilege, so every row of the tables in
// specs/sandboxed_php_plugins.md design 2 that does not depend on the user
// switch runs here, on every `go test`, with real PHP making raw system calls
// through FFI. The installed setuid launcher is checked from the outside by
// tests/security/parser_jail_gate.sh.

import (
	"bufio"
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

// fenceEnv carries the run's options to the re-executed test binary.
const fenceEnv = "JJ_TEST_FENCE"
const supervisorEnv = "JJ_TEST_SUPERVISOR"
const scratchTestEnv = "JJ_TEST_SCRATCH"

type fenceOpts struct {
	Reads   []string `json:"reads"`
	ReadPHP []string `json:"read_php"`
	Scratch string   `json:"scratch"`
	AS      uint64   `json:"as"`
	Argv    []string `json:"argv"`
	// StdinFile is --stdin-file=1; StdinLimit stands in for the file-size limit.
	StdinFile  bool   `json:"stdin_file"`
	StdinLimit uint64 `json:"stdin_limit"`
}

// TestMain doubles as the fenced child and as a stand-in supervisor when the
// test re-executes its own binary.
func TestMain(m *testing.M) {
	if os.Getenv(supervisorEnv) != "" {
		standInSupervisor()
		return
	}
	if os.Getenv(scratchTestEnv) != "" {
		s := makeScratch(65534, 65534)
		var st syscall.Stat_t
		if err := syscall.Fstat(s.fd, &st); err != nil || st.Uid != 65534 || st.Mode&0777 != 0700 {
			fail(1, "scratch folder not the run's: %v uid=%d mode=%o", err, st.Uid, st.Mode&0777)
		}
		s.remove()
		os.Stdout.WriteString("scratch ok\n")
		return
	}
	if raw := os.Getenv(fenceEnv); raw != "" {
		fencedChild(raw)
		return
	}
	if os.Getenv(readRequestEnv) != "" {
		readRequestChild()
		return
	}
	os.Exit(m.Run())
}

// fencedChild is stage 2 without the user switch: the same ruleset, then
// fenceAndExec itself, so the tie, the input file, the filter, the cap and the
// exec run here in the order the launcher runs them.
func fencedChild(raw string) {
	var f fenceOpts
	if err := json.Unmarshal([]byte(raw), &f); err != nil {
		fail(exitUsage, "bad test options: %v", err)
	}
	supervisor := os.Getppid()
	o := options{reads: f.Reads, readPHP: f.ReadPHP, argv: f.Argv, rlimitAS: f.AS}
	if f.Scratch != "" {
		o.scratch = 1 << 20
	}
	if f.StdinFile {
		o.stdinFile = true
		o.rlimitFsize = f.StdinLimit
		o.argv = withStdinFile(o.argv, f.Scratch)
	}
	realCmd, interp, _, ok := resolveCommand(f.Argv[0])
	if !ok {
		fail(exitUsage, "not a runnable program: %s", f.Argv[0])
	}
	rs, env, scratchFD, err := buildRuleset(o, realCmd, interp, f.Scratch, os.Getuid())
	if err != nil {
		fail(exitUsage, "%v", err)
	}
	argv0, _ := syscall.BytePtrFromString(realCmd)
	argvp, _ := syscall.SlicePtrFromStrings(o.argv)
	envp, _ := syscall.SlicePtrFromStrings(env)
	fenceAndExec(o, rs, scratchFD, supervisor, nil, realCmd, argv0, argvp, envp)
}

// standInSupervisor starts one fenced child, prints its pid, and waits to be
// killed: what a supervisor killed from outside looks like to its child.
func standInSupervisor() {
	cmd := exec.Command(os.Args[0])
	cmd.Env = []string{fenceEnv + "=" + os.Getenv(supervisorEnv)}
	// The child reads what this process was given to read: a test that holds
	// the other end of that pipe decides when, if ever, the input ends.
	cmd.Stdin = os.Stdin
	if err := cmd.Start(); err != nil {
		fail(1, "%v", err)
	}
	os.Stdout.WriteString(strconv.Itoa(cmd.Process.Pid) + "\n")
	time.Sleep(60 * time.Second)
}

func needFence(t *testing.T) string {
	t.Helper()
	if landlockABI() < minLandlockABI {
		t.Skipf("Landlock ABI %d here; the fence needs %d", landlockABI(), minLandlockABI)
	}
	php, err := exec.LookPath("php")
	if err != nil {
		t.Skip("no php")
	}
	return php
}

func runFenced(t *testing.T, f fenceOpts) (string, error) {
	t.Helper()
	raw, _ := json.Marshal(f)
	cmd := exec.Command(os.Args[0])
	cmd.Env = []string{fenceEnv + "=" + string(raw)}
	out, err := cmd.CombinedOutput()
	return string(out), err
}

func writeFile(t *testing.T, p, body string, mode os.FileMode) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(p), 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p, []byte(body), mode); err != nil {
		t.Fatal(err)
	}
}

func TestFenceRefusesEveryRow(t *testing.T) {
	php := needFence(t)
	dir := t.TempDir()
	secret := filepath.Join(dir, "outside", "secret.php")
	owned := filepath.Join(dir, "outside", "owned.txt")
	writeFile(t, secret, "<?php $db_password = 'x';", 0600)
	writeFile(t, owned, "mine", 0600)
	readdir := filepath.Join(dir, "granted")
	writeFile(t, filepath.Join(readdir, "ok.txt"), "ok", 0644)
	if err := os.Symlink(secret, filepath.Join(readdir, "link_to_secret")); err != nil {
		t.Fatal(err)
	}
	phpdir := filepath.Join(dir, "includes")
	writeFile(t, filepath.Join(phpdir, "code.php"), "<?php", 0644)
	writeFile(t, filepath.Join(phpdir, "key.txt"), "a key beside the code", 0644)

	b := make([]byte, 6)
	_, _ = rand.Read(b)
	scratch := scratchParent + "/" + scratchPrefix + "test" + hex.EncodeToString(b)
	if err := os.Mkdir(scratch, 0700); err != nil {
		t.Fatal(err)
	}
	defer os.RemoveAll(scratch)

	helper := exec.Command("sleep", "60")
	if err := helper.Start(); err != nil {
		t.Fatal(err)
	}
	defer helper.Process.Kill()

	probe, _ := filepath.Abs("testdata/fence_probe.php")
	cfg, _ := json.Marshal(map[string]interface{}{
		"secret": secret, "owned": owned, "readdir": readdir, "phpdir": phpdir,
		"scratch": scratch, "helper": helper.Process.Pid,
	})
	out, err := runFenced(t, fenceOpts{
		Reads:   []string{probe, readdir},
		ReadPHP: []string{phpdir},
		Scratch: scratch,
		Argv: []string{php, "-n", "-d", "extension=ffi", "-d", "ffi.enable=1", "-d", "extension=mbstring",
			"-d", "extension=dom", "-d", "display_errors=stderr", probe, string(cfg)},
	})
	if err != nil {
		t.Fatalf("fenced probe failed: %v\n%s", err, out)
	}

	reachable := map[string]bool{
		"read a granted file":                              true,
		"read a .php file under a php grant":               true,
		"list a php grant folder (names only)":             true,
		"write the run scratch folder":                     true,
		"read own limits (prlimit pid 0)":                  true,
		"signal itself (signal 0)":                         true,
		"fcntl F_GETFL (allowed)":                          true,
		"stat the secret file (accepted: names and sizes)": true,
		"php://temp in memory":                             true,
		"time zones":                                       true,
		"mbstring and dom":                                 true,
		"done":                                             true,
	}
	seen := 0
	sc := bufio.NewScanner(strings.NewReader(out))
	for sc.Scan() {
		parts := strings.SplitN(sc.Text(), "\t", 2)
		if len(parts) != 2 {
			continue
		}
		seen++
		name, got := parts[0], parts[1]
		want := "refused"
		if reachable[name] {
			want = "reachable"
		}
		if !strings.HasPrefix(got, want) {
			t.Errorf("%-55s got %s, want %s", name, got, want)
		}
	}
	if os.Getenv("JJ_SHOW") != "" {
		t.Log("\n" + out)
	}
	if seen < 40 || !strings.Contains(out, "done\treachable") {
		t.Fatalf("the probe did not run to the end (%d rows):\n%s", seen, out)
	}
}

// A grant that is a link, or passes through one, is refused before anything
// runs: a plugin's src/ swapped for a link to config/ would otherwise be
// granted.
func TestGrantThroughALinkIsRefused(t *testing.T) {
	needFence(t)
	dir := t.TempDir()
	real := filepath.Join(dir, "config")
	writeFile(t, filepath.Join(real, "Globalvars_site.php"), "<?php", 0600)
	if err := os.Symlink(real, filepath.Join(dir, "src")); err != nil {
		t.Fatal(err)
	}
	linkedParent := filepath.Join(dir, "plugins")
	if err := os.Symlink(dir, linkedParent); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{filepath.Join(dir, "src"), filepath.Join(linkedParent, "config"), real + "/", "relative/src", "/"} {
		o := options{reads: []string{p}}
		if _, _, _, err := buildRuleset(o, "/bin/true", "", "", os.Getuid()); err == nil {
			t.Errorf("grant %s must be refused", p)
		}
		o = options{readPHP: []string{p}}
		if _, _, _, err := buildRuleset(o, "/bin/true", "", "", os.Getuid()); err == nil {
			t.Errorf("php grant %s must be refused", p)
		}
	}
	if _, _, _, err := buildRuleset(options{reads: []string{real}}, "/bin/true", "", "", os.Getuid()); err != nil {
		t.Errorf("a plain folder must be grantable: %v", err)
	}
}

// A killed supervisor takes the fenced run with it.
func TestKilledSupervisorKillsTheRun(t *testing.T) {
	php := needFence(t)
	raw, _ := json.Marshal(fenceOpts{Argv: []string{php, "-n", "-r", "sleep(30);"}})
	sup := exec.Command(os.Args[0])
	sup.Env = []string{supervisorEnv + "=" + string(raw)}
	stdout, _ := sup.StdoutPipe()
	if err := sup.Start(); err != nil {
		t.Fatal(err)
	}
	line, err := bufio.NewReader(stdout).ReadString('\n')
	if err != nil {
		t.Fatal(err)
	}
	child, _ := strconv.Atoi(strings.TrimSpace(line))
	time.Sleep(500 * time.Millisecond) // let the child reach PHP
	if syscall.Kill(child, 0) != nil {
		t.Fatal("the fenced run never started")
	}
	_ = sup.Process.Kill()
	_, _ = sup.Process.Wait()
	for i := 0; i < 40; i++ {
		if b, err := os.ReadFile("/proc/" + strconv.Itoa(child) + "/stat"); err != nil || strings.Contains(string(b), ") Z ") {
			return
		}
		time.Sleep(50 * time.Millisecond)
	}
	_ = syscall.Kill(child, syscall.SIGKILL)
	t.Fatal("the fenced run outlived its supervisor")
}

// The copy of standard input blocks for as long as the caller's bytes take. A
// supervisor killed in that time (the kernel's memory killer, in a small
// container) must take the child with it: the tie is made before the copy. The
// test holds the pipe's other end open, so nothing but the tie can end the child.
func TestKilledSupervisorKillsTheCopy(t *testing.T) {
	php := needFence(t)
	scratch := testScratch(t)
	raw, _ := json.Marshal(fenceOpts{Scratch: scratch, StdinFile: true, StdinLimit: 1 << 20,
		Argv: []string{php, "-n", "-r", `echo "the command ran";`, stdinFileToken}})
	r, w, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	defer w.Close()
	sup := exec.Command(os.Args[0])
	sup.Env = []string{supervisorEnv + "=" + string(raw)}
	sup.Stdin = r
	stdout, _ := sup.StdoutPipe()
	if err := sup.Start(); err != nil {
		t.Fatal(err)
	}
	r.Close()
	line, err := bufio.NewReader(stdout).ReadString('\n')
	if err != nil {
		t.Fatal(err)
	}
	child, _ := strconv.Atoi(strings.TrimSpace(line))
	if _, err := w.Write([]byte("the first bytes, and then nothing")); err != nil {
		t.Fatal(err)
	}
	// Wait until the child is inside the copy: the file exists and holds them.
	inCopy := false
	for i := 0; i < 60 && !inCopy; i++ {
		if st, err := os.Stat(scratch + "/" + stdinFileName); err == nil && st.Size() > 0 {
			inCopy = true
		} else {
			time.Sleep(50 * time.Millisecond)
		}
	}
	if !inCopy || syscall.Kill(child, 0) != nil {
		_ = sup.Process.Kill()
		t.Fatal("the fenced child never reached the copy")
	}
	_ = sup.Process.Kill()
	_, _ = sup.Process.Wait()
	for i := 0; i < 40; i++ {
		if b, err := os.ReadFile("/proc/" + strconv.Itoa(child) + "/stat"); err != nil || strings.Contains(string(b), ") Z ") {
			return
		}
		time.Sleep(50 * time.Millisecond)
	}
	_ = syscall.Kill(child, syscall.SIGKILL)
	t.Fatal("the child went on copying after its supervisor was killed")
}

// The address-space cap is set by the launcher itself, just before the exec.
func TestAddressSpaceCap(t *testing.T) {
	php := needFence(t)
	out, err := runFenced(t, fenceOpts{AS: 256 << 20, Argv: []string{php, "-n", "-d", "memory_limit=-1", "-r", `$a = str_repeat("x", 400 * 1024 * 1024); echo strlen($a);`}})
	if err == nil {
		t.Fatalf("a 400 MB string under a 256 MB cap must fail, got %q", out)
	}
	out, err = runFenced(t, fenceOpts{AS: 256 << 20, Argv: []string{php, "-n", "-r", `echo strlen(str_repeat("x", 1 << 20));`}})
	if err != nil || strings.TrimSpace(out) != "1048576" {
		t.Fatalf("a small run under the cap must work: %v %q", err, out)
	}
}

// The launcher runs as root under whatever service called it, and Ubuntu's
// postfix.service drops CAP_FOWNER from its bounding set: every report a mail
// pipe handed the jail was refused at the scratch folder's chmod (2026-11-29).
// The folder is made, handed over and removed with CAP_FOWNER gone. Root only.
func TestScratchWithoutFowner(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root: the launcher's scratch folder is made as root")
	}
	setpriv, err := exec.LookPath("setpriv")
	if err != nil {
		t.Skip("no setpriv")
	}
	cmd := exec.Command(setpriv, "--bounding-set=-fowner", "--inh-caps=-fowner", os.Args[0])
	cmd.Env = []string{scratchTestEnv + "=1"}
	out, err := cmd.CombinedOutput()
	if err != nil || !strings.Contains(string(out), "scratch ok") {
		t.Fatalf("scratch folder without CAP_FOWNER: %v %q", err, out)
	}
}

// runFencedStdin is runFenced with bytes on the child's standard input.
func runFencedStdin(t *testing.T, f fenceOpts, stdin []byte) (string, error) {
	t.Helper()
	raw, _ := json.Marshal(f)
	cmd := exec.Command(os.Args[0])
	cmd.Env = []string{fenceEnv + "=" + string(raw)}
	cmd.Stdin = bytes.NewReader(stdin)
	out, err := cmd.CombinedOutput()
	return string(out), err
}

func testScratch(t *testing.T) string {
	t.Helper()
	b := make([]byte, 6)
	_, _ = rand.Read(b)
	scratch := scratchParent + "/" + scratchPrefix + "test" + hex.EncodeToString(b)
	if err := os.Mkdir(scratch, 0700); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(scratch) })
	return scratch
}

// --stdin-file: a program that reads a file and not its standard input (qpdf)
// finds the caller's bytes in a file of its own in the run's folder, named in
// its arguments where the token was, and reads nothing on standard input.
func TestStdinFile(t *testing.T) {
	php := needFence(t)
	// Every byte value, more than one buffer of them: nothing is read as text.
	input := make([]byte, 200*1024)
	for i := range input {
		input[i] = byte(i * 7)
	}
	want := sha256.Sum256(input)
	scratch := testScratch(t)
	code := `echo hash_file("sha256", $argv[1]), "|", $argv[1], "|", strlen((string)stream_get_contents(STDIN)), "|", $argv[2];`
	out, err := runFencedStdin(t, fenceOpts{
		Scratch: scratch, StdinFile: true, StdinLimit: 1 << 20,
		Argv: []string{php, "-n", "-r", code, stdinFileToken, "x" + stdinFileToken},
	}, input)
	if err != nil {
		t.Fatalf("fenced run failed: %v\n%s", err, out)
	}
	path := scratch + "/" + stdinFileName
	// The file's bytes; its path where the token stood; nothing on standard
	// input; and an argument that only contains the token left as it was.
	if out != hex.EncodeToString(want[:])+"|"+path+"|0|x"+stdinFileToken {
		t.Fatalf("the command saw %q", out)
	}
	var st syscall.Stat_t
	if err := syscall.Lstat(path, &st); err != nil || st.Mode&syscall.S_IFMT != syscall.S_IFREG ||
		st.Mode&0777 != 0600 || int(st.Uid) != os.Getuid() || st.Size != int64(len(input)) {
		t.Fatalf("the input file is not the run's own 0600 file of %d bytes: %v mode=%o uid=%d size=%d",
			len(input), err, st.Mode&0777, st.Uid, st.Size)
	}
}

// An input over the limit is refused by the launcher and the command never
// runs; so is a run whose folder already holds a file by that name.
func TestStdinFileRefusals(t *testing.T) {
	php := needFence(t)
	ran := `echo "the command ran";`

	scratch := testScratch(t)
	out, err := runFencedStdin(t, fenceOpts{
		Scratch: scratch, StdinFile: true, StdinLimit: 100 * 1024,
		Argv: []string{php, "-n", "-r", ran, stdinFileToken},
	}, make([]byte, 100*1024+1))
	var ee *exec.ExitError
	if !errors.As(err, &ee) || ee.ExitCode() != exitUsage || !strings.Contains(out, "input is larger than the scratch folder allows") || strings.Contains(out, "the command ran") {
		t.Fatalf("an input one byte over the limit must be refused with 125: %v %q", err, out)
	}
	if st, err := os.Stat(scratch + "/" + stdinFileName); err != nil || st.Size() > 100*1024 {
		t.Fatalf("the refused copy must not pass the limit on disk: %v", err)
	}

	// Exactly at the limit is allowed.
	scratch = testScratch(t)
	out, err = runFencedStdin(t, fenceOpts{
		Scratch: scratch, StdinFile: true, StdinLimit: 100 * 1024,
		Argv: []string{php, "-n", "-r", `echo filesize($argv[1]);`, stdinFileToken},
	}, make([]byte, 100*1024))
	if err != nil || out != "102400" {
		t.Fatalf("an input exactly at the limit must run: %v %q", err, out)
	}

	// The limit counts in whole pages, as the supervisor's sum of the folder
	// does: 5000 allows one page and not a byte of the second.
	for size, runs := range map[int]bool{4096: true, 4097: false} {
		scratch = testScratch(t)
		out, err = runFencedStdin(t, fenceOpts{
			Scratch: scratch, StdinFile: true, StdinLimit: 5000,
			Argv: []string{php, "-n", "-r", `echo filesize($argv[1]);`, stdinFileToken},
		}, make([]byte, size))
		if runs != (err == nil) {
			t.Fatalf("a limit of 5000 and an input of %d: ran=%v, want %v (%q)", size, err == nil, runs, out)
		}
	}

	// A file already there is never written through, link or not.
	scratch = testScratch(t)
	victim := filepath.Join(t.TempDir(), "victim")
	writeFile(t, victim, "untouched", 0600)
	if err := os.Symlink(victim, scratch+"/"+stdinFileName); err != nil {
		t.Fatal(err)
	}
	out, err = runFencedStdin(t, fenceOpts{
		Scratch: scratch, StdinFile: true, StdinLimit: 1 << 20,
		Argv: []string{php, "-n", "-r", ran, stdinFileToken},
	}, []byte("overwrite"))
	if !errors.As(err, &ee) || ee.ExitCode() != exitUsage || strings.Contains(out, "the command ran") {
		t.Fatalf("a name already taken must be refused with 125: %v %q", err, out)
	}
	if b, _ := os.ReadFile(victim); string(b) != "untouched" {
		t.Fatalf("the launcher wrote through a link: %q", b)
	}

	// Empty input is an empty file, not a refusal.
	scratch = testScratch(t)
	out, err = runFencedStdin(t, fenceOpts{
		Scratch: scratch, StdinFile: true, StdinLimit: 1 << 20,
		Argv: []string{php, "-n", "-r", `echo filesize($argv[1]);`, stdinFileToken},
	}, nil)
	if err != nil || out != "0" {
		t.Fatalf("an empty input must give an empty file: %v %q", err, out)
	}
}
