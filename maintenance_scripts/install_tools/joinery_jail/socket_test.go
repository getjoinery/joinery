package main

import (
	"encoding/binary"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"
)

const readRequestEnv = "JOINERY_JAIL_TEST_READ_REQUEST"

// readRequestChild is the serving side's reader, alone: it reads one request
// from descriptor 3 and prints what arrived.
func readRequestChild() {
	args, fds := readRequest(serveConnFD)
	fmt.Printf("args=%q fds=%d\n", args, len(fds))
}

func socketPair(t *testing.T) (int, *os.File) {
	t.Helper()
	p, err := syscall.Socketpair(syscall.AF_UNIX, syscall.SOCK_STREAM|syscall.SOCK_CLOEXEC, 0)
	if err != nil {
		t.Fatal(err)
	}
	return p[0], os.NewFile(uintptr(p[1]), "conn")
}

// reader starts the child with its end of the pair as descriptor 3.
func reader(t *testing.T, theirs *os.File) *exec.Cmd {
	t.Helper()
	cmd := exec.Command(os.Args[0])
	cmd.Env = []string{readRequestEnv + "=1"}
	cmd.ExtraFiles = []*os.File{theirs}
	return cmd
}

func frame(args []string) []byte {
	body := encodeRequest(args)
	msg := make([]byte, 4, 4+len(body))
	binary.BigEndian.PutUint32(msg, uint32(len(body)))
	return append(msg, body...)
}

func TestRequestRoundTrip(t *testing.T) {
	for _, args := range [][]string{
		{"--", "/usr/bin/true"},
		{"--read=/a b", "--timeout=5", "--", "php", "", "x\ny", "--"},
	} {
		got, err := decodeRequest(encodeRequest(args))
		if err != nil || strings.Join(got, "\x01") != strings.Join(args, "\x01") {
			t.Fatalf("round trip of %q gave %q, %v", args, got, err)
		}
	}
	for _, bad := range [][]byte{nil, {}, []byte("no end")} {
		if _, err := decodeRequest(bad); err == nil {
			t.Fatalf("decodeRequest(%q) accepted", bad)
		}
	}
}

func TestReadRequestTakesArgumentsAndDescriptors(t *testing.T) {
	mine, theirs := socketPair(t)
	defer syscall.Close(mine)
	cmd := reader(t, theirs)
	out := &strings.Builder{}
	cmd.Stdout = out
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	theirs.Close()
	msg := frame([]string{"--watch-fd=9", "--", "/usr/bin/true", "a b"})
	// The descriptors ride with the first bytes; the rest comes after, in pieces.
	if _, err := syscall.SendmsgN(mine, msg[:3], syscall.UnixRights(0, 1, 2, 2), nil, 0); err != nil {
		t.Fatal(err)
	}
	time.Sleep(50 * time.Millisecond)
	syscall.Write(mine, msg[3:10])
	time.Sleep(50 * time.Millisecond)
	syscall.Write(mine, msg[10:])
	if err := cmd.Wait(); err != nil {
		t.Fatalf("reader failed: %v", err)
	}
	want := `args=["--watch-fd=9" "--" "/usr/bin/true" "a b"] fds=4`
	if strings.TrimSpace(out.String()) != want {
		t.Fatalf("got %q, want %q", out.String(), want)
	}
}

func TestReadRequestRefusals(t *testing.T) {
	run := func(send func(fd int)) (string, int, time.Duration) {
		mine, theirs := socketPair(t)
		defer syscall.Close(mine)
		cmd := reader(t, theirs)
		errOut := &strings.Builder{}
		cmd.Stderr = errOut
		began := time.Now()
		if err := cmd.Start(); err != nil {
			t.Fatal(err)
		}
		theirs.Close()
		send(mine)
		err := cmd.Wait()
		code := 0
		if ee, ok := err.(*exec.ExitError); ok {
			code = ee.ExitCode()
		}
		return errOut.String(), code, time.Since(began)
	}
	// Nothing sent: refused when the wait runs out, not held for ever.
	said, code, took := run(func(fd int) {})
	if code != exitUsage || !strings.Contains(said, "did not arrive in time") || took < 4*time.Second || took > 8*time.Second {
		t.Fatalf("silent caller: code %d after %v, said %q", code, took, said)
	}
	// A length past the limit.
	said, code, _ = run(func(fd int) {
		var head [4]byte
		binary.BigEndian.PutUint32(head[:], requestMax+1)
		syscall.Write(fd, head[:])
	})
	if code != exitUsage || !strings.Contains(said, "malformed request") {
		t.Fatalf("oversized: code %d, said %q", code, said)
	}
	// A body that does not end an argument.
	said, code, _ = run(func(fd int) {
		var head [4]byte
		binary.BigEndian.PutUint32(head[:], 3)
		syscall.Write(fd, append(head[:], 'a', 'b', 'c'))
	})
	if code != exitUsage || !strings.Contains(said, "malformed request") {
		t.Fatalf("unterminated: code %d, said %q", code, said)
	}
	// The caller goes away part-way.
	said, code, took = run(func(fd int) {
		syscall.Write(fd, []byte{0, 0})
		syscall.Shutdown(fd, syscall.SHUT_RDWR)
	})
	if code != exitUsage || took > 3*time.Second {
		t.Fatalf("caller gone: code %d after %v, said %q", code, took, said)
	}
	// More descriptors than a request has.
	said, code, _ = run(func(fd int) {
		msg := frame([]string{"--", "/usr/bin/true"})
		syscall.SendmsgN(fd, msg, syscall.UnixRights(0, 1, 2, 2, 2), nil, 0)
	})
	if code != exitUsage || !strings.Contains(said, "malformed request") {
		t.Fatalf("five descriptors: code %d, said %q", code, said)
	}
}

func TestCommandIsRoots(t *testing.T) {
	real, err := filepath.EvalSymlinks("/usr/bin/env")
	if err != nil {
		t.Skip("no /usr/bin/env")
	}
	var st syscall.Stat_t
	if err := syscall.Stat(real, &st); err != nil {
		t.Fatal(err)
	}
	if !commandIsRoots(real, &st) {
		t.Fatalf("%s is the system's own program and was refused", real)
	}
	if os.Getuid() == 0 {
		t.Skip("the refusals below need an account that is not root")
	}
	// A copy an ordinary account made: not root's, and in a folder it can write.
	dir := t.TempDir()
	copyPath := filepath.Join(dir, "env")
	b, _ := os.ReadFile(real)
	if err := os.WriteFile(copyPath, b, 0755); err != nil {
		t.Fatal(err)
	}
	syscall.Stat(copyPath, &st)
	if commandIsRoots(copyPath, &st) {
		t.Fatal("a program an ordinary account wrote was accepted")
	}
	// Root's own file reached through a folder someone else can write: the
	// name could be made to mean another file.
	syscall.Stat(real, &st)
	if commandIsRoots(filepath.Join(dir, "env"), &st) {
		t.Fatal("a path under a folder another account can write was accepted")
	}
}

func TestGrantsHeldToRoots(t *testing.T) {
	roots := []string{"/var/www/html/site1", "/usr"}
	for p, want := range map[string]bool{
		"/var/www/html/site1":             true,
		"/var/www/html/site1/public_html": true,
		"/var/www/html/site10":            false,
		"/var/www/html":                   false,
		"/usr/bin/qpdf":                   true,
		"/usrx":                           false,
		"/home/someone":                   false,
		"/tmp/x":                          false,
	} {
		if underARoot(p, roots) != want {
			t.Fatalf("underARoot(%s) = %v, want %v", p, !want, want)
		}
	}
	keep := rootsFile
	defer func() { rootsFile = keep }()

	// No grants asked: nothing to read, nothing refused.
	rootsFile = "/nonexistent/jail-roots"
	if err := grantsAllowed(options{}); err != nil {
		t.Fatalf("a run with no grants was refused: %v", err)
	}
	// Grants asked and no list: refused.
	if err := grantsAllowed(options{reads: []string{"/usr/bin"}}); err == nil {
		t.Fatal("a grant was allowed with no list of roots")
	}
	if os.Getuid() == 0 {
		rootsFile = filepath.Join(t.TempDir(), "roots")
		os.WriteFile(rootsFile, []byte("# sites\n/var/www/html/site1\n\n/usr\n"), 0644)
		if err := grantsAllowed(options{reads: []string{"/usr/bin"}, readPHP: []string{"/var/www/html/site1/includes"}}); err != nil {
			t.Fatalf("grants under the roots were refused: %v", err)
		}
		if err := grantsAllowed(options{reads: []string{"/usr/../etc"}}); err == nil {
			t.Fatal("a path that leaves a root by .. was allowed")
		}
		if err := grantsAllowed(options{readPHP: []string{"/home/someone"}}); err == nil {
			t.Fatal("a --read-php outside the roots was allowed")
		}
		os.WriteFile(rootsFile, []byte("relative/path\n"), 0644)
		if _, err := readRoots(); err == nil {
			t.Fatal("a list with a relative path was accepted")
		}
		return
	}
	// A list an ordinary account wrote is no list.
	rootsFile = filepath.Join(t.TempDir(), "roots")
	os.WriteFile(rootsFile, []byte("/\n/home\n"), 0644)
	if err := grantsAllowed(options{reads: []string{"/home/someone"}}); err == nil {
		t.Fatal("a list of roots that is not root's own was believed")
	}
}

func TestSocketRunDeadlineHasACeiling(t *testing.T) {
	defer func() { throughSocket = false }()
	throughSocket = false
	o, err := parse([]string{"--timeout=900", "--", "/usr/bin/true"})
	if err != nil || o.timeout != 900 {
		t.Fatalf("setuid path: timeout %d, %v", o.timeout, err)
	}
	throughSocket = true
	o, err = parse([]string{"--timeout=900", "--", "/usr/bin/true"})
	if err != nil || o.timeout != socketTimeout || o.rlimitCPU != socketTimeout+5 {
		t.Fatalf("socket path: timeout %d cpu %d, %v", o.timeout, o.rlimitCPU, err)
	}
	o, _ = parse([]string{"--timeout=30", "--", "/usr/bin/true"})
	if o.timeout != 30 {
		t.Fatalf("socket path: a timeout under the ceiling became %d", o.timeout)
	}
}

func TestFeaturesNameTheSocket(t *testing.T) {
	_, err := parse(nil)
	if err == nil || !strings.Contains(err.Error(), "JOINERY_JAIL_FEATURES=watch-fd,stdin-file,socket") {
		t.Fatalf("usage line: %v", err)
	}
}

func TestPoolWorkersAddUp(t *testing.T) {
	dir := t.TempDir()
	os.MkdirAll(filepath.Join(dir, "8.5", "fpm", "pool.d"), 0755)
	os.WriteFile(filepath.Join(dir, "8.5", "fpm", "pool.d", "a.conf"), []byte("[a]\npm = dynamic\npm.max_children = 12\n;pm.max_children = 99\n"), 0644)
	os.WriteFile(filepath.Join(dir, "8.5", "fpm", "pool.d", "b.conf"), []byte("[b]\n  pm.max_children=5\npm.max_children = 30 \n"), 0644)
	os.WriteFile(filepath.Join(dir, "8.5", "fpm", "pool.d", "c.conf"), []byte("[c]\npm = ondemand\n"), 0644)
	if got := poolWorkers(filepath.Join(dir, "*", "fpm", "pool.d", "*.conf")); got != 42 {
		t.Fatalf("pool workers summed to %d, want 42", got)
	}
	if got := daemonLimit(7); got != 7 {
		t.Fatalf("a fixed limit became %d", got)
	}
}

func TestSlotsHoldToTheLimit(t *testing.T) {
	s := newSlots(2)
	s.take()
	s.take()
	took := make(chan struct{})
	go func() { s.take(); close(took) }()
	select {
	case <-took:
		t.Fatal("a third run started with two slots")
	case <-time.After(100 * time.Millisecond):
	}
	s.give()
	select {
	case <-took:
	case <-time.After(time.Second):
		t.Fatal("a freed slot was not taken")
	}
	// A reload that raises the limit lets a waiting run in.
	go s.take()
	time.Sleep(50 * time.Millisecond)
	s.setLimit(3)
	time.Sleep(100 * time.Millisecond)
	s.mu.Lock()
	running := s.running
	s.mu.Unlock()
	if running != 3 {
		t.Fatalf("%d running after the limit rose to 3", running)
	}
}

func TestRequestArgumentCount(t *testing.T) {
	many := make([]string, requestArgs+1)
	for i := range many {
		many[i] = "a"
	}
	if _, err := decodeRequest(encodeRequest(many)); err == nil {
		t.Fatal("more arguments than a request holds were accepted")
	}
}
