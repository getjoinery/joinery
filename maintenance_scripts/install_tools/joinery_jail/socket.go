// The socket entrance (specs/php_service_sandbox.md, Piece 2).
//
// A caller that cannot become root (a PHP service with "no new privileges")
// gets nothing from the setuid bit: this binary starts as the caller. It then
// acts as a CLIENT: it hands its command line and its standard descriptors to
// a root process over a Unix socket and exits with the run's code.
//
// The root side is two small roles of this same binary:
//
//	--daemon   listens, checks who connected, and starts one --serve process
//	           per connection. It reads nothing a caller sent.
//	--serve    reads one request from its connection, takes the caller's
//	           descriptors as its own 0, 1 and 2, and becomes the supervisor
//	           the setuid path would have been.
//
// A run through the socket is held to more than a setuid run, because its
// caller is fenced and the run is not inside that fence: the command must be a
// root-owned program nobody else can write or replace, every --read and
// --read-php must lie under a root that root listed, and the deadline has a
// ceiling. The run ends when its caller's connection closes.
package main

import (
	"bufio"
	"encoding/binary"
	"errors"
	"fmt"
	"os"
	"os/signal"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

const (
	socketDir     = "/run/joinery-jail"
	socketPath    = socketDir + "/launch.sock"
	entranceEnv   = "JOINERY_JAIL_ENTRANCE"
	entranceMark  = "socket"
	serveConnFD   = 3
	peerEnv       = "JOINERY_JAIL_PEER"
	requestMax    = 1 << 20 // one command line, in bytes
	requestArgs   = 4096    // and in arguments
	requestWait   = 5 * time.Second
	socketTimeout = 120 // seconds: the longest a socket caller may hold a slot
	daemonSpare   = 8   // serving processes beyond the pools' workers: cron and inbound mail
	daemonMaxTop  = 4096
	poolGlob      = "/etc/php/*/fpm/pool.d/*.conf"
)

// throughSocket is true in a supervisor serving a socket request and in the
// stage 2 it starts: the stricter rules apply to both.
// rootsFile is where root lists the folders a socket run may be granted reads
// under. A variable so a test can name its own.
var rootsFile = "/etc/joinery/jail-roots"

var throughSocket bool

// exitReport, when set, tells the socket's caller the code this process is
// about to exit with.
var exitReport func(code int)

func reportAndExit(code int) {
	if exitReport != nil {
		exitReport(code)
	}
	os.Exit(code)
}

// ---- the client ----------------------------------------------------------------

func client() {
	fd, err := syscall.Socket(syscall.AF_UNIX, syscall.SOCK_STREAM|syscall.SOCK_CLOEXEC, 0)
	if err == nil {
		err = syscall.Connect(fd, &syscall.SockaddrUnix{Name: socketPath})
	}
	if err != nil {
		fail(exitUsage, "not running as root, and the launcher's daemon does not answer on %s (%v): install_parser_jail.sh installs both", socketPath, err)
	}
	args := os.Args[1:]
	rights := []int{0, 1, 2}
	for _, a := range args {
		if a == "--" {
			break
		}
		if strings.HasPrefix(a, "--watch-fd=") {
			n, convErr := strconv.Atoi(a[len("--watch-fd="):])
			if convErr != nil || n < 3 {
				fail(exitUsage, "option --watch-fd: %q is not a descriptor above 2", a[len("--watch-fd="):])
			}
			rights = append(rights, n)
		}
	}
	if len(rights) > 4 {
		fail(exitUsage, "option --watch-fd given more than once")
	}
	body := encodeRequest(args)
	if len(body) > requestMax {
		fail(exitUsage, "the command line is longer than the launcher's daemon takes")
	}
	msg := make([]byte, 4, 4+len(body))
	binary.BigEndian.PutUint32(msg, uint32(len(body)))
	msg = append(msg, body...)
	// The descriptors ride with the first bytes; the rest follows plainly.
	n, err := syscall.SendmsgN(fd, msg, syscall.UnixRights(rights...), nil, 0)
	if err != nil {
		fail(exitUsage, "cannot hand the run to the launcher's daemon: %v", err)
	}
	for off := n; off < len(msg); {
		w, err := syscall.Write(fd, msg[off:])
		if err == syscall.EINTR {
			continue
		}
		if err != nil {
			fail(exitUsage, "cannot hand the run to the launcher's daemon: %v", err)
		}
		off += w
	}
	// The run holds its own copies now. Keeping ours would hold the caller's
	// read of the run's output open until this process ends.
	if devnull, err := syscall.Open("/dev/null", syscall.O_RDWR|syscall.O_CLOEXEC, 0); err == nil {
		_ = syscall.Dup3(devnull, 0, 0)
		_ = syscall.Dup3(devnull, 1, 0)
		syscall.Close(devnull)
	}
	// A caller that goes away takes this process with it, and the closed
	// connection ends the run.
	caller := os.Getppid()
	go func() {
		for {
			time.Sleep(scratchPoll)
			if os.Getppid() != caller {
				os.Exit(exitUsage)
			}
		}
	}()
	var code [4]byte
	for got := 0; got < 4; {
		r, err := syscall.Read(fd, code[got:])
		if err == syscall.EINTR {
			continue
		}
		if r <= 0 || err != nil {
			fail(exitUsage, "the launcher's daemon ended the connection without a result")
		}
		got += r
	}
	os.Exit(int(binary.BigEndian.Uint32(code[:])))
}

// A request is the arguments, each followed by a zero byte.
func encodeRequest(args []string) []byte {
	var b []byte
	for _, a := range args {
		b = append(b, a...)
		b = append(b, 0)
	}
	return b
}

func decodeRequest(b []byte) ([]string, error) {
	if len(b) == 0 || b[len(b)-1] != 0 {
		return nil, errors.New("malformed request")
	}
	parts := strings.Split(string(b[:len(b)-1]), "\x00")
	if len(parts) > requestArgs {
		return nil, errors.New("malformed request")
	}
	return parts, nil
}

// ---- the daemon ----------------------------------------------------------------

var poolWorkersRe = regexp.MustCompile(`(?m)^\s*pm\.max_children\s*=\s*([0-9]+)\s*$`)

// poolWorkers adds up the worker limit of every PHP pool on the machine: the
// most web requests there can be at once, each of which may ask for a run.
func poolWorkers(glob string) int {
	files, _ := filepath.Glob(glob)
	total := 0
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		// A pool file sets it once; the last setting is the one PHP uses.
		if m := poolWorkersRe.FindAllSubmatch(b, -1); len(m) > 0 {
			if n, err := strconv.Atoi(string(m[len(m)-1][1])); err == nil && n > 0 && n <= daemonMaxTop {
				total += n
			}
		}
	}
	return total
}

func daemonLimit(fixed int) int {
	if fixed > 0 {
		return fixed
	}
	n := poolWorkers(poolGlob) + daemonSpare
	if n > daemonMaxTop {
		n = daemonMaxTop
	}
	return n
}

// slots counts the serving processes running against a limit that a reload
// may change.
type slots struct {
	mu      sync.Mutex
	free    *sync.Cond
	running int
	limit   int
}

func newSlots(limit int) *slots {
	s := &slots{limit: limit}
	s.free = sync.NewCond(&s.mu)
	return s
}

func (s *slots) take() {
	s.mu.Lock()
	for s.running >= s.limit {
		s.free.Wait()
	}
	s.running++
	s.mu.Unlock()
}

func (s *slots) give() {
	s.mu.Lock()
	s.running--
	s.mu.Unlock()
	s.free.Broadcast()
}

func (s *slots) setLimit(n int) {
	s.mu.Lock()
	s.limit = n
	s.mu.Unlock()
	s.free.Broadcast()
}

func daemon(args []string) {
	if syscall.Getuid() != 0 || syscall.Geteuid() != 0 {
		fail(exitUsage, "--daemon is started by root (its unit, or a container's supervisor)")
	}
	peer := ""
	fixed := 0
	for _, a := range args {
		switch {
		case strings.HasPrefix(a, "--peer="):
			peer = a[len("--peer="):]
		case strings.HasPrefix(a, "--max="):
			n, err := strconv.Atoi(a[len("--max="):])
			if err != nil || n < 1 || n > daemonMaxTop {
				fail(exitUsage, "--max: %q is not between 1 and %d", a[len("--max="):], daemonMaxTop)
			}
			fixed = n
		default:
			fail(exitUsage, "usage: joinery-jail --daemon --peer=USER [--max=N]")
		}
	}
	u, err := user.Lookup(peer)
	if peer == "" || err != nil {
		fail(exitUsage, "--peer: no such user %q", peer)
	}
	peerUID, err1 := strconv.Atoi(u.Uid)
	peerGID, err2 := strconv.Atoi(u.Gid)
	if err1 != nil || err2 != nil || peerUID == 0 {
		fail(exitUsage, "--peer: %s is not an ordinary account", peer)
	}
	self, err := os.Readlink("/proc/self/exe")
	if err != nil || self == "" {
		fail(exitUsage, "cannot find my own binary: %v", err)
	}

	if err := os.Mkdir(socketDir, 0755); err != nil && !os.IsExist(err) {
		fail(exitUsage, "%s: %v", socketDir, err)
	}
	var dst syscall.Stat_t
	if err := syscall.Lstat(socketDir, &dst); err != nil || dst.Mode&syscall.S_IFMT != syscall.S_IFDIR || !rootOnly(&dst) {
		fail(exitUsage, "%s is not a folder only root may write", socketDir)
	}
	// One daemon a machine. A second copy would take the socket's name from
	// the first and leave its callers nowhere to connect; the lock is held
	// for this process's life and goes with it.
	lock, err := syscall.Open(socketDir+"/daemon.lock", syscall.O_RDWR|syscall.O_CREAT|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0600)
	if err != nil {
		fail(exitUsage, "%s/daemon.lock: %v", socketDir, err)
	}
	if err := syscall.Flock(lock, syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		fail(exitUsage, "the launcher's daemon is already running here")
	}
	_ = syscall.Unlink(socketPath)
	ln, err := syscall.Socket(syscall.AF_UNIX, syscall.SOCK_STREAM|syscall.SOCK_CLOEXEC, 0)
	if err != nil {
		fail(exitUsage, "socket: %v", err)
	}
	// Made closed to everyone, then opened to the one group: nobody connects
	// in between.
	old := syscall.Umask(0177)
	err = syscall.Bind(ln, &syscall.SockaddrUnix{Name: socketPath})
	syscall.Umask(old)
	if err != nil {
		fail(exitUsage, "bind %s: %v", socketPath, err)
	}
	if err := syscall.Chown(socketPath, 0, peerGID); err != nil {
		fail(exitUsage, "chown %s: %v", socketPath, err)
	}
	if err := syscall.Chmod(socketPath, 0660); err != nil {
		fail(exitUsage, "chmod %s: %v", socketPath, err)
	}
	if err := syscall.Listen(ln, 128); err != nil {
		fail(exitUsage, "listen: %v", err)
	}
	devnull, err := syscall.Open("/dev/null", syscall.O_RDWR|syscall.O_CLOEXEC, 0)
	if err != nil {
		fail(exitUsage, "/dev/null: %v", err)
	}

	// One slot per run. With every slot taken nothing is accepted, and a new
	// caller waits in the listen queue on its own clock.
	run := newSlots(daemonLimit(fixed))
	sigs := make(chan os.Signal, 4)
	signal.Notify(sigs, syscall.SIGTERM, syscall.SIGINT, syscall.SIGHUP)
	go func() {
		for sig := range sigs {
			if sig == syscall.SIGHUP {
				// A reload: the pools may have changed.
				run.setLimit(daemonLimit(fixed))
				continue
			}
			_ = syscall.Unlink(socketPath)
			os.Exit(0)
		}
	}()

	env := append(append([]string{}, childEnv...), peerEnv+"="+strconv.Itoa(peerUID))
	for {
		run.take()
		conn, _, err := syscall.Accept4(ln, syscall.SOCK_CLOEXEC)
		if err != nil {
			run.give()
			if err == syscall.EINTR || err == syscall.ECONNABORTED {
				continue
			}
			fmt.Fprintf(os.Stderr, "joinery-jail: accept: %v\n", err)
			time.Sleep(100 * time.Millisecond)
			continue
		}
		if !peerIs(conn, peerUID) {
			syscall.Close(conn)
			run.give()
			continue
		}
		pid, err := syscall.ForkExec(self, []string{"joinery-jail", "--serve"}, &syscall.ProcAttr{
			Dir:   "/",
			Env:   env,
			Files: []uintptr{uintptr(devnull), uintptr(devnull), 2, uintptr(conn)},
		})
		syscall.Close(conn)
		if err != nil {
			fmt.Fprintf(os.Stderr, "joinery-jail: cannot start a serving process: %v\n", err)
			run.give()
			continue
		}
		go func(pid int) {
			var ws syscall.WaitStatus
			for {
				_, err := syscall.Wait4(pid, &ws, 0, nil)
				if err == syscall.EINTR {
					continue
				}
				break
			}
			run.give()
		}(pid)
	}
}

// peerIs reports whether the process at the other end of conn is the web
// user's, or root's. Anyone else is refused, and the refusal logged.
func peerIs(conn, uid int) bool {
	cred, err := syscall.GetsockoptUcred(conn, syscall.SOL_SOCKET, syscall.SO_PEERCRED)
	if err != nil {
		return false
	}
	if int(cred.Uid) == uid || cred.Uid == 0 {
		return true
	}
	fmt.Fprintf(os.Stderr, "joinery-jail: refused a connection from uid %d\n", cred.Uid)
	return false
}

// ---- the serving side ------------------------------------------------------------

func serve() {
	// The same door stage 2 has: the setuid bit gives an ordinary caller the
	// effective uid only, so the real uid tells root's own start from theirs.
	if syscall.Getuid() != 0 || syscall.Geteuid() != 0 {
		fail(exitUsage, "--serve is started by the launcher's daemon")
	}
	// Who connected is asked of the kernel again here, by the process that
	// acts on what they sent.
	peerUID, err := strconv.Atoi(os.Getenv(peerEnv))
	if err != nil || peerUID <= 0 || !peerIs(serveConnFD, peerUID) {
		fail(exitUsage, "--serve has no connection from the web user")
	}
	syscall.CloseOnExec(serveConnFD)
	throughSocket = true
	exitReport = func(code int) {
		var b [4]byte
		binary.BigEndian.PutUint32(b[:], uint32(code))
		_, _ = syscall.Write(serveConnFD, b[:])
	}

	args, fds := readRequest(serveConnFD)
	if len(fds) != 3 && len(fds) != 4 {
		fail(exitUsage, "a request carries standard input, output and error, and at most a watch pipe")
	}
	watch := -1
	for i, a := range args {
		if a == "--" {
			break
		}
		if strings.HasPrefix(a, "--watch-fd=") {
			if len(fds) != 4 || watch >= 0 {
				fail(exitUsage, "--watch-fd names a descriptor the request did not carry")
			}
			// The pipe arrived under a number of this process's own choosing.
			nfd, _, e := syscall.RawSyscall(syscall.SYS_FCNTL, uintptr(fds[3]), syscall.F_DUPFD_CLOEXEC, 10)
			if e != 0 {
				fail(exitUsage, "--watch-fd: %v", e)
			}
			syscall.Close(fds[3])
			watch = int(nfd)
			args[i] = "--watch-fd=" + strconv.Itoa(watch)
		}
	}
	if len(fds) == 4 && watch < 0 {
		fail(exitUsage, "a fourth descriptor came with no --watch-fd")
	}
	// From here what this process says reaches the caller's own standard error.
	for i := 0; i < 3; i++ {
		if err := syscall.Dup3(fds[i], i, 0); err != nil {
			fail(exitUsage, "cannot take the caller's descriptors: %v", err)
		}
		syscall.Close(fds[i])
	}
	superviseRun(args, serveConnFD)
}

// readRequest reads one length-prefixed command line and the descriptors
// that came with it, inside requestWait in all.
func readRequest(conn int) ([]string, []int) {
	until := time.Now().Add(requestWait)
	var fds []int
	closeAll := func() {
		for _, fd := range fds {
			syscall.Close(fd)
		}
	}
	recv := func(buf []byte) int {
		oob := make([]byte, syscall.CmsgSpace(8*4))
		for {
			// What is left of the one clock, asked again after every
			// interrupted wait.
			left := time.Until(until)
			if left <= 0 {
				closeAll()
				fail(exitUsage, "the request did not arrive in time")
			}
			tv := syscall.NsecToTimeval(left.Nanoseconds())
			if err := syscall.SetsockoptTimeval(conn, syscall.SOL_SOCKET, syscall.SO_RCVTIMEO, &tv); err != nil {
				closeAll()
				fail(exitUsage, "cannot set the request deadline: %v", err)
			}
			n, oobn, flags, _, err := syscall.Recvmsg(conn, buf, oob, syscall.MSG_CMSG_CLOEXEC)
			if err == syscall.EINTR {
				continue
			}
			if oobn > 0 {
				if msgs, perr := syscall.ParseSocketControlMessage(oob[:oobn]); perr == nil {
					for _, m := range msgs {
						if got, rerr := syscall.ParseUnixRights(&m); rerr == nil {
							fds = append(fds, got...)
						}
					}
				}
			}
			if err != nil || n <= 0 || flags&syscall.MSG_CTRUNC != 0 || len(fds) > 4 {
				closeAll()
				if err == syscall.EAGAIN {
					fail(exitUsage, "the request did not arrive in time")
				}
				fail(exitUsage, "malformed request")
			}
			return n
		}
	}
	var head [4]byte
	for got := 0; got < 4; {
		got += recv(head[got:])
	}
	size := int(binary.BigEndian.Uint32(head[:]))
	if size <= 0 || size > requestMax {
		closeAll()
		fail(exitUsage, "malformed request")
	}
	body := make([]byte, size)
	for got := 0; got < size; {
		got += recv(body[got:])
	}
	args, err := decodeRequest(body)
	if err != nil {
		closeAll()
		fail(exitUsage, "%v", err)
	}
	var zero syscall.Timeval
	_ = syscall.SetsockoptTimeval(conn, syscall.SOL_SOCKET, syscall.SO_RCVTIMEO, &zero)
	return args, fds
}

// ---- what a socket run is held to -------------------------------------------------

// rootOnly reports whether a file's owner and mode leave it to root alone to
// change.
func rootOnly(st *syscall.Stat_t) bool {
	return st.Uid == 0 && st.Mode&0022 == 0
}

// commandIsRoots: the program is root's, nobody else may write it, and every
// folder above it is the same, so the path the exec names cannot be made to
// mean another file. st is the program's, from the descriptor that was
// opened and checked.
func commandIsRoots(real string, st *syscall.Stat_t) bool {
	if !rootOnly(st) {
		return false
	}
	for dir := filepath.Dir(real); ; dir = filepath.Dir(dir) {
		var ds syscall.Stat_t
		if err := syscall.Lstat(dir, &ds); err != nil || ds.Mode&syscall.S_IFMT != syscall.S_IFDIR || !rootOnly(&ds) {
			return false
		}
		if dir == "/" {
			return true
		}
	}
}

// readRoots is the list root wrote of where a socket run may be granted
// reads: one absolute, clean path a line. The file must be root's alone; a
// file that is missing or anyone else's grants nothing.
func readRoots() ([]string, error) {
	fd, err := syscall.Open(rootsFile, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("%s: %v", rootsFile, err)
	}
	f := os.NewFile(uintptr(fd), rootsFile)
	defer f.Close()
	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil || st.Mode&syscall.S_IFMT != syscall.S_IFREG || !rootOnly(&st) {
		return nil, fmt.Errorf("%s is not a file only root may write", rootsFile)
	}
	var roots []string
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		if !filepath.IsAbs(line) || filepath.Clean(line) != line || line == "/" {
			return nil, fmt.Errorf("%s: %q is not an absolute, clean path other than /", rootsFile, line)
		}
		roots = append(roots, line)
	}
	if err := sc.Err(); err != nil {
		return nil, fmt.Errorf("%s: %v", rootsFile, err)
	}
	return roots, nil
}

func underARoot(p string, roots []string) bool {
	for _, r := range roots {
		if p == r || strings.HasPrefix(p, r+"/") {
			return true
		}
	}
	return false
}

// grantsAllowed holds every --read and --read-php of a socket run to the
// listed roots. A path that is not absolute and clean is refused here, so
// the comparison is of the folder it names; the grant itself then refuses
// one that passes through a link (openExact).
func grantsAllowed(o options) error {
	if len(o.reads) == 0 && len(o.readPHP) == 0 {
		return nil
	}
	roots, err := readRoots()
	if err != nil {
		return err
	}
	for _, p := range append(append([]string{}, o.reads...), o.readPHP...) {
		if !filepath.IsAbs(p) || filepath.Clean(p) != p || !underARoot(p, roots) {
			return fmt.Errorf("grant %s: outside the folders this server's launcher may read for a fenced caller", p)
		}
	}
	return nil
}

// watchConn closes gone when the caller's connection ends.
func watchConn(conn int, gone chan struct{}) {
	buf := make([]byte, 64)
	for {
		n, err := syscall.Read(conn, buf)
		if err == syscall.EINTR {
			continue
		}
		if n <= 0 || err != nil {
			close(gone)
			return
		}
	}
}
