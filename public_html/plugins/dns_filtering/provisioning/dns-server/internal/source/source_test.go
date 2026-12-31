package source

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"scrolldaddy-dns/internal/blocklist"
	"scrolldaddy-dns/internal/ruleset"
	"scrolldaddy-dns/internal/snapshot"
	"scrolldaddy-dns/internal/store"
)

// fakeSite answers the snapshot action like a Joinery site, until it is
// told to fail.
type fakeSite struct {
	srv     *httptest.Server
	mu      sync.Mutex
	snap    snapshot.Snapshot
	failing bool
	failFor int // this many answers more
	calls   int32
}

func newFakeSite(t *testing.T, snap snapshot.Snapshot) *fakeSite {
	f := &fakeSite{snap: snap}
	f.srv = httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		atomic.AddInt32(&f.calls, 1)
		f.mu.Lock()
		defer f.mu.Unlock()
		if f.failing || f.failFor > 0 {
			f.failFor--
			w.WriteHeader(http.StatusBadGateway)
			fmt.Fprint(w, "<html>bad gateway</html>")
			return
		}
		var body map[string]string
		b, _ := io.ReadAll(r.Body)
		json.Unmarshal(b, &body)
		var data []byte
		if body["if_version"] == f.snap.Version {
			data, _ = json.Marshal(map[string]interface{}{"version": f.snap.Version, "unchanged": true})
		} else {
			data, _ = json.Marshal(f.snap)
		}
		fmt.Fprintf(w, `{"api_version":"1.0","data":%s}`, data)
	}))
	t.Cleanup(f.srv.Close)
	return f
}

func (f *fakeSite) set(fn func(*fakeSite)) {
	f.mu.Lock()
	fn(f)
	f.mu.Unlock()
}

func (f *fakeSite) site() snapshot.Site {
	return snapshot.Site{Base: f.srv.URL, PublicKey: "public_k", SecretKey: "secret_k"}
}

// fakeLists serves blocklists: 20 domains named after the path, unless the
// path is marked failing.
type fakeLists struct {
	srv     *httptest.Server
	mu      sync.Mutex
	failing map[string]bool
	gets    map[string]int
}

func newFakeLists(t *testing.T) *fakeLists {
	l := &fakeLists{failing: map[string]bool{}, gets: map[string]int{}}
	l.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		l.mu.Lock()
		l.gets[r.URL.Path]++
		fail := l.failing[r.URL.Path]
		l.mu.Unlock()
		if fail {
			http.Error(w, "forbidden", http.StatusForbidden)
			return
		}
		name := strings.Trim(r.URL.Path, "/")
		for i := 0; i < 20; i++ {
			fmt.Fprintf(w, "0.0.0.0 %s%d.example.com\n", name, i)
		}
	}))
	t.Cleanup(l.srv.Close)
	return l
}

func (l *fakeLists) url(name string) string { return l.srv.URL + "/" + name }

func (l *fakeLists) fail(name string, v bool) {
	l.mu.Lock()
	l.failing["/"+name] = v
	l.mu.Unlock()
}

func sampleSnapshot(version, uid string, sources map[string][]string) snapshot.Snapshot {
	return snapshot.Snapshot{
		Version: version,
		Devices: []snapshot.Device{{ID: 1, UID: uid, Timezone: "UTC"}},
		Blocks: []snapshot.Block{{ID: 1, DeviceID: 1, Name: "Always", AlwaysOn: true,
			Filters: []snapshot.Rule{{Key: "ads", Action: 0}}}},
		BlocklistSources: snapshot.Sources{Categories: sources, SkipDomains: []string{"localhost"}},
	}
}

type rig struct {
	c   *ruleset.Cache
	st  *store.Store
	mgr *Manager
}

func newRig(t *testing.T, dir string, sites ...*fakeSite) rig {
	var tlsSrv *httptest.Server
	var list []snapshot.Site
	for _, s := range sites {
		tlsSrv = s.srv
		list = append(list, s.site())
	}
	cfg := tlsSrv.Client().Transport.(*http.Transport).TLSClientConfig.Clone()
	st, err := store.New(dir)
	if err != nil {
		t.Fatal(err)
	}
	c := ruleset.New()
	mgr := New(Options{
		Sites:      list,
		Client:     snapshot.NewClient(3*time.Second, cfg, "test"),
		ListClient: blocklist.NewHTTPClient(3 * time.Second),
		Store:      st,
		Cache:      c,
		Interval:   time.Minute,
		Refresh:    24 * time.Hour,
		UserAgent:  "test",
	})
	return rig{c, st, mgr}
}

func TestOneFailingSiteKeepsItsDataAndTheOtherUpdates(t *testing.T) {
	lists := newFakeLists(t)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{"ads": {lists.url("ads")}}))
	b := newFakeSite(t, sampleSnapshot("b1", "uid-b", map[string][]string{"ads": {lists.url("ads")}}))
	r := newRig(t, t.TempDir(), a, b)
	ctx := context.Background()

	if err := r.mgr.Poll(ctx); err != nil {
		t.Fatal(err)
	}
	if r.c.GetDevice("uid-a") == nil || r.c.GetDevice("uid-b") == nil {
		t.Fatal("both sites' devices are loaded")
	}

	a.set(func(f *fakeSite) { f.failing = true })
	b.set(func(f *fakeSite) {
		f.snap = sampleSnapshot("b2", "uid-b2", map[string][]string{"ads": {lists.url("ads")}})
	})
	if err := r.mgr.Poll(ctx); err == nil || !strings.Contains(err.Error(), a.site().Host()) {
		t.Errorf("the poll names the failing site: %v", err)
	}
	if r.c.GetDevice("uid-a") == nil {
		t.Error("the failing site's last data is kept")
	}
	if r.c.GetDevice("uid-b2") == nil || r.c.GetDevice("uid-b") != nil {
		t.Error("the answering site's new data replaces its old")
	}
	if !r.mgr.Health().SourceOK {
		t.Error("a site that answered within three intervals still counts as ok")
	}
	r.mgr.mu.Lock()
	r.mgr.sites[0].lastOK = time.Now().Add(-4 * time.Minute)
	r.mgr.mu.Unlock()
	h := r.mgr.Health()
	if h.SourceOK || h.Sources[0].OK || !h.Sources[1].OK {
		t.Errorf("health names the site that has not answered for three intervals: %+v", h)
	}
	for _, s := range h.Sources {
		if strings.Contains(fmt.Sprint(s), "secret_k") || strings.Contains(fmt.Sprint(s), "public_k") {
			t.Error("health names hosts, never keys")
		}
	}
}

// Logged says whose query logs stay. A site that did not answer leaves it
// without an answer, never with that site's devices missing.
func TestLoggedNeedsEverySite(t *testing.T) {
	a, b := sampleSnapshot("a1", "uid-a", nil), sampleSnapshot("b1", "uid-b", nil)
	a.Devices[0].LogQueries = true
	a.Devices = append(a.Devices, snapshot.Device{ID: 2, UID: "uid-off", Timezone: "UTC"})
	b.Devices[0].LogQueries = true
	siteA, siteB := newFakeSite(t, a), newFakeSite(t, b)
	r := newRig(t, t.TempDir(), siteA, siteB)
	if _, ok := r.mgr.Logged(); ok {
		t.Error("before the first poll there is no answer")
	}
	siteB.set(func(f *fakeSite) { f.failing = true })
	r.mgr.Poll(context.Background())
	if _, ok := r.mgr.Logged(); ok {
		t.Error("with a site not answering there is no answer")
	}
	siteB.set(func(f *fakeSite) { f.failing = false })
	r.mgr.Poll(context.Background())
	uids, ok := r.mgr.Logged()
	if !ok || len(uids) != 2 || !uids["uid-a"] || !uids["uid-b"] {
		t.Errorf("Logged() = %v, %v; want the two logged devices", uids, ok)
	}
	siteB.set(func(f *fakeSite) { f.failing = true })
	r.mgr.Poll(context.Background())
	if _, ok := r.mgr.Logged(); ok {
		t.Error("nor once a site stops answering")
	}
}

func TestUnchangedSnapshotIsCheap(t *testing.T) {
	lists := newFakeLists(t)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{"ads": {lists.url("ads")}}))
	r := newRig(t, t.TempDir(), a)
	ctx := context.Background()
	r.mgr.Poll(ctx)
	before := r.c.Stats().LastSnapshot
	time.Sleep(5 * time.Millisecond)
	r.mgr.Poll(ctx)
	if r.c.Stats().LastSnapshot != before {
		t.Error("an unchanged answer does not rebuild the cache")
	}
	if !r.mgr.Health().SourceOK {
		t.Error("an unchanged answer still counts as the site answering")
	}
}

func TestListsPerURL(t *testing.T) {
	lists := newFakeLists(t)
	shared := lists.url("tif")
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{
		"ip_malware": {shared},
		"ai_malware": {shared, lists.url("phish")},
		"ads":        {lists.url("ads")},
	}))
	r := newRig(t, t.TempDir(), a)
	ctx := context.Background()
	r.mgr.Poll(ctx)
	if missing := r.mgr.RefreshLists(ctx); len(missing) != 0 {
		t.Fatalf("missing %v", missing)
	}
	if lists.gets["/tif"] != 1 {
		t.Errorf("a URL two categories share is downloaded once, got %d", lists.gets["/tif"])
	}
	if st := r.c.Stats(); st.BlocklistURLs != 3 || st.BlocklistDomains != 60 {
		t.Errorf("held once per URL: %+v", st)
	}
	if !r.c.IsDomainBlocked("tif3.example.com", "ip_malware") || !r.c.IsDomainBlocked("phish3.example.com", "ai_malware") ||
		!r.c.IsDomainBlocked("tif3.example.com", "ai_malware") || r.c.IsDomainBlocked("phish3.example.com", "ip_malware") {
		t.Error("a category blocks exactly its URLs' domains")
	}

	// A failed refresh keeps the URL's previous list (B2).
	lists.fail("ads", true)
	r.mgr.mu.Lock()
	for _, ls := range r.mgr.lists {
		ls.fetched = time.Now().Add(-48 * time.Hour)
	}
	r.mgr.mu.Unlock()
	r.mgr.RefreshLists(ctx)
	if !r.c.IsDomainBlocked("ads1.example.com", "ads") {
		t.Error("a URL that fails to refresh keeps its previous list")
	}
}

func TestReadinessAndDeadSources(t *testing.T) {
	lists := newFakeLists(t)
	lists.fail("dead", true)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{
		"ads":          {lists.url("ads")},
		"cryptominers": {lists.url("dead")},
	}))
	r := newRig(t, t.TempDir(), a)
	ctx := context.Background()

	if r.mgr.Ready() {
		t.Error("nothing loaded is not ready")
	}
	r.mgr.Poll(ctx)
	if r.mgr.Ready() {
		t.Error("a snapshot with its lists not yet tried is not ready")
	}
	missing := r.mgr.RefreshLists(ctx)
	if !r.mgr.Ready() {
		t.Error("ready once every list is loaded or tried, even with a dead source")
	}
	if len(missing) != 1 || missing[0] != lists.url("dead") {
		t.Errorf("the dead source is named: %v", missing)
	}
	if h := r.mgr.Health(); len(h.BlocklistsMissing) != 1 {
		t.Errorf("health names the missing list: %+v", h)
	}
}

func TestStartupFiltersFromDiskWithEverySiteUnreachable(t *testing.T) {
	dir := t.TempDir()
	lists := newFakeLists(t)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{"ads": {lists.url("ads")}}))
	first := newRig(t, dir, a)
	ctx := context.Background()
	if err := first.mgr.Prime(ctx, false); err != nil {
		t.Fatal(err)
	}

	// A restart with the site and the lists both gone.
	a.set(func(f *fakeSite) { f.failing = true })
	lists.fail("ads", true)
	second := newRig(t, dir, a)
	if n := second.mgr.LoadDisk(); n != 1 {
		t.Fatalf("loaded %d site(s) from disk", n)
	}
	if !second.mgr.Ready() {
		t.Fatal("a full disk cache is ready before any fetch")
	}
	if second.c.GetDevice("uid-a") == nil || !second.c.IsDomainBlocked("ads7.example.com", "ads") {
		t.Error("devices and lists come back from disk")
	}
	second.mgr.Poll(ctx)
	if second.c.GetDevice("uid-a") == nil {
		t.Error("a failed poll after startup keeps the cached copy")
	}
}

func TestStartupFromDiskIsNotHeldByADeadSource(t *testing.T) {
	dir := t.TempDir()
	lists := newFakeLists(t)
	lists.fail("dead", true)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{
		"ads": {lists.url("ads")}, "cryptominers": {lists.url("dead")},
	}))
	if err := newRig(t, dir, a).mgr.Prime(context.Background(), true); err != nil {
		t.Fatal(err)
	}
	restarted := newRig(t, dir, a)
	restarted.mgr.LoadDisk()
	if !restarted.mgr.Ready() {
		t.Error("a restart with every site on disk filters at once, though one source has never downloaded")
	}
	if missing := restarted.mgr.Missing(); len(missing) != 1 {
		t.Errorf("the dead source is still named, and still retried: %v", missing)
	}
}

func TestPrime(t *testing.T) {
	lists := newFakeLists(t)
	lists.fail("dead", true)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{
		"ads": {lists.url("ads")}, "cryptominers": {lists.url("dead")},
	}))
	ctx := context.Background()

	err := newRig(t, t.TempDir(), a).mgr.Prime(ctx, false)
	if err == nil || !strings.Contains(err.Error(), lists.url("dead")) {
		t.Errorf("prime fails naming a list that has never downloaded: %v", err)
	}
	if err := newRig(t, t.TempDir(), a).mgr.Prime(ctx, true); err != nil {
		t.Errorf("--allow-missing goes ahead: %v", err)
	}

	primePause = 0
	defer func() { primePause = 5 * time.Second }()
	a.set(func(f *fakeSite) { f.failFor = 2 })
	if err := newRig(t, t.TempDir(), a).mgr.Prime(ctx, true); err != nil {
		t.Errorf("a site that answers the third time is an answer: %v", err)
	}
	a.set(func(f *fakeSite) { f.failing = true })
	if err := newRig(t, t.TempDir(), a).mgr.Prime(ctx, true); err == nil {
		t.Error("prime fails when a site does not answer, whatever --allow-missing says")
	}
}

func TestRunCallsOnReady(t *testing.T) {
	lists := newFakeLists(t)
	a := newFakeSite(t, sampleSnapshot("a1", "uid-a", map[string][]string{"ads": {lists.url("ads")}}))
	r := newRig(t, t.TempDir(), a)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	ready := make(chan struct{})
	go r.mgr.Run(ctx, make(chan struct{}), func() { close(ready) })
	select {
	case <-ready:
	case <-time.After(10 * time.Second):
		t.Fatal("onReady never ran")
	}
	if r.c.GetDevice("uid-a") == nil || !r.c.IsDomainBlocked("ads0.example.com", "ads") {
		t.Error("when onReady runs the cache is filled")
	}
}

func ads(urls ...string) map[string][]string { return map[string][]string{"ads": urls} }

func (r rig) blocked(name, cat string) bool { return r.c.IsDomainBlocked(name+"3.example.com", cat) }

// The fault of 2.0: a changed address unblocked its category until the new
// address answered.
func TestAChangedAddressUnblocksNothing(t *testing.T) {
	dir, ctx := t.TempDir(), context.Background()
	lists := newFakeLists(t)
	site := newFakeSite(t, sampleSnapshot("v1", "uid", map[string][]string{"ads": {lists.url("old")}, "gone": {lists.url("gone")}}))
	r := newRig(t, dir, site)
	if err := r.mgr.Prime(ctx, false); err != nil {
		t.Fatal(err)
	}

	lists.fail("new", true)
	site.set(func(f *fakeSite) { f.snap = sampleSnapshot("v2", "uid", ads(lists.url("new"))) })
	r.mgr.Poll(ctx)
	if !r.blocked("old", "ads") {
		t.Fatal("the category is blocked from its old list while the new one has not been tried")
	}
	if r.blocked("gone", "gone") || r.c.HasList(lists.url("gone")) {
		t.Error("a category no site names any more goes at once")
	}
	if missing := r.mgr.RefreshLists(ctx); len(missing) != 1 || missing[0] != lists.url("new") {
		t.Errorf("the new address is what is missing: %v", missing)
	}
	if !r.blocked("old", "ads") {
		t.Error("nor does a refusal by the new address unblock it")
	}

	// A restart in between, with the lists' host still refusing.
	r = newRig(t, dir, site)
	r.mgr.LoadDisk()
	if !r.mgr.Ready() || !r.blocked("old", "ads") {
		t.Error("a restart keeps the old list in force")
	}
	if err := r.mgr.Prime(ctx, false); err != nil {
		t.Errorf("prime goes ahead: the category is covered by its old list: %v", err)
	}

	// The address changes again before it ever answered.
	lists.fail("newer", true)
	site.set(func(f *fakeSite) { f.snap = sampleSnapshot("v3", "uid", ads(lists.url("newer"))) })
	r.mgr.Poll(ctx)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("old", "ads") || len(r.mgr.Missing()) != 1 {
		t.Errorf("the last list that loaded stays through a second change: missing %v", r.mgr.Missing())
	}

	lists.fail("newer", false)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("newer", "ads") || r.blocked("old", "ads") || r.c.HasList(lists.url("old")) {
		t.Error("the old list goes as soon as the new one is in")
	}
	r = newRig(t, dir, site)
	r.mgr.LoadDisk()
	if r.blocked("old", "ads") || !r.blocked("newer", "ads") {
		t.Error("and a restart does not bring it back")
	}
}

func TestOldListsWaitForEveryNewOneAndNoOther(t *testing.T) {
	ctx := context.Background()
	lists := newFakeLists(t)
	lists.fail("dead", true)
	lists.fail("b2", true)
	site := newFakeSite(t, sampleSnapshot("v1", "uid", ads(lists.url("a"), lists.url("b"), lists.url("dead"))))
	r := newRig(t, t.TempDir(), site)
	r.mgr.Poll(ctx)
	r.mgr.RefreshLists(ctx)

	site.set(func(f *fakeSite) {
		f.snap = sampleSnapshot("v2", "uid", ads(lists.url("a2"), lists.url("b2"), lists.url("dead")))
	})
	r.mgr.Poll(ctx)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("a2", "ads") || !r.blocked("a", "ads") || !r.blocked("b", "ads") {
		t.Error("with one new list in and one not, the old ones stay")
	}
	lists.fail("b2", false)
	r.mgr.RefreshLists(ctx)
	if r.blocked("a", "ads") || r.blocked("b", "ads") || !r.blocked("b2", "ads") {
		t.Error("with both in they go, though a source that never loaded still has not")
	}

	// Taking one address out of a category needs no wait.
	site.set(func(f *fakeSite) { f.snap = sampleSnapshot("v3", "uid", ads(lists.url("a2"), lists.url("dead"))) })
	r.mgr.Poll(ctx)
	if r.blocked("b2", "ads") || !r.blocked("a2", "ads") {
		t.Error("a list taken out goes at once when nothing new is awaited")
	}
}

func TestPrimeCoversOnlyWhatAnOldListCovers(t *testing.T) {
	dir, ctx := t.TempDir(), context.Background()
	lists := newFakeLists(t)
	site := newFakeSite(t, sampleSnapshot("v1", "uid", ads(lists.url("a"))))
	newRig(t, dir, site).mgr.Prime(ctx, false)
	lists.fail("b", true)
	site.set(func(f *fakeSite) {
		f.snap = sampleSnapshot("v2", "uid", map[string][]string{"ads": {lists.url("a")}, "malware": {lists.url("b")}})
	})
	if err := newRig(t, dir, site).mgr.Prime(ctx, false); err == nil || !strings.Contains(err.Error(), lists.url("b")) {
		t.Errorf("a new category with no list at all still fails the prime: %v", err)
	}
}

func TestOtherAddressesAreTriedInOrder(t *testing.T) {
	ctx := context.Background()
	lists := newFakeLists(t)
	snap := sampleSnapshot("v1", "uid", ads(lists.url("first")))
	snap.BlocklistSources.Mirrors = map[string][]string{lists.url("first"): {lists.url("second"), lists.url("third")}}
	site := newFakeSite(t, snap)
	r := newRig(t, t.TempDir(), site)
	lists.fail("first", true)
	lists.fail("second", true)
	r.mgr.Poll(ctx)
	if missing := r.mgr.RefreshLists(ctx); len(missing) != 0 {
		t.Fatalf("missing %v", missing)
	}
	if !r.blocked("third", "ads") || lists.gets["/second"] != 1 {
		t.Error("the first address that answers gives the list, the others tried before it in order")
	}

	lists.fail("first", false)
	age(r, 25*time.Hour)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("first", "ads") || r.blocked("third", "ads") || lists.gets["/third"] != 1 {
		t.Error("an address that answers is asked first, and the others are left alone")
	}

	lists.fail("first", true)
	lists.fail("third", true)
	age(r, 25*time.Hour)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("first", "ads") {
		t.Error("with every address refusing, the last list stays")
	}
	r.mgr.mu.Lock()
	said := r.mgr.lists[lists.url("first")].lastErr
	r.mgr.mu.Unlock()
	if !strings.Contains(said, lists.url("second")) || !strings.Contains(said, lists.url("third")) {
		t.Errorf("the error names every address tried: %s", said)
	}
}

func age(r rig, by time.Duration) {
	r.mgr.mu.Lock()
	for _, ls := range r.mgr.lists {
		ls.fetched, ls.since = time.Now().Add(-by), time.Now().Add(-by)
	}
	r.mgr.mu.Unlock()
}

func TestStaleLists(t *testing.T) {
	ctx := context.Background()
	lists := newFakeLists(t)
	lists.fail("dead", true)
	site := newFakeSite(t, sampleSnapshot("v1", "uid", map[string][]string{
		"ads": {lists.url("a")}, "malware": {lists.url("a"), lists.url("b")}, "miners": {lists.url("dead")}}))
	r := newRig(t, t.TempDir(), site)
	r.mgr.Poll(ctx)
	r.mgr.RefreshLists(ctx)
	if h := r.mgr.Health(); h.BlocklistsStale != 0 || len(h.StaleCategories) != 0 {
		t.Errorf("lists downloaded today are not stale: %+v", h)
	}
	age(r, 71*time.Hour)
	if h := r.mgr.Health(); h.BlocklistsStale != 0 {
		t.Errorf("nor before three days: %+v", h)
	}
	age(r, 73*time.Hour)
	if h := r.mgr.Health(); h.BlocklistsStale != 3 || strings.Join(h.StaleCategories, ",") != "ads,malware,miners" {
		t.Errorf("after three days each list counts once, a never-downloaded one too: %+v", h)
	}
	r.mgr.RefreshLists(ctx)
	if h := r.mgr.Health(); h.BlocklistsStale != 1 || strings.Join(h.StaleCategories, ",") != "miners" {
		t.Errorf("a download clears it: %+v", h)
	}
	r.mgr.opt.Refresh = 48 * time.Hour
	age(r, 100*time.Hour)
	if h := r.mgr.Health(); h.BlocklistsStale != 0 {
		t.Errorf("a server set to refresh less often gets three refreshes: %+v", h)
	}
}

func TestSourceDownSince(t *testing.T) {
	ctx := context.Background()
	a, b := newFakeSite(t, sampleSnapshot("a1", "uid-a", nil)), newFakeSite(t, sampleSnapshot("b1", "uid-b", nil))
	r := newRig(t, t.TempDir(), a, b)
	started := r.mgr.started
	if h := r.mgr.Health(); !h.SourceDownSince.Equal(started) {
		t.Errorf("a site that never answered counts from the start: %v", h.SourceDownSince)
	}
	r.mgr.Poll(ctx)
	if h := r.mgr.Health(); !h.SourceDownSince.IsZero() {
		t.Errorf("with every site answering there is no date: %v", h.SourceDownSince)
	}
	hours := func(n int) time.Time { return time.Now().Add(-time.Duration(n) * time.Hour) }
	first := hours(5)
	r.mgr.mu.Lock()
	r.mgr.sites[0].lastOK, r.mgr.sites[1].lastOK = hours(2), first
	r.mgr.mu.Unlock()
	if h := r.mgr.Health(); !h.SourceDownSince.Equal(first) {
		t.Errorf("the site silent for longest gives the date: %v", h.SourceDownSince)
	}
}

// A copy kept by a version that dropped the fields it did not know is good to
// filter from, but the site must be asked for the whole answer.
func TestAPartialCopyIsAskedForAgain(t *testing.T) {
	dir, ctx := t.TempDir(), context.Background()
	lists := newFakeLists(t)
	lists.fail("first", true)
	snap := sampleSnapshot("v1", "uid", ads(lists.url("first")))
	r := newRig(t, dir, newFakeSite(t, snap))
	site := newFakeSite(t, snap)
	site.snap.BlocklistSources.Mirrors = map[string][]string{lists.url("first"): {lists.url("second")}}
	r.st.SaveSnapshot(site.site().Base, &snap, time.Now()) // no Raw: a partial copy, same version

	r = newRig(t, dir, site)
	r.mgr.LoadDisk()
	if r.c.GetDevice("uid") == nil {
		t.Fatal("the partial copy filters")
	}
	r.mgr.Poll(ctx)
	r.mgr.RefreshLists(ctx)
	if !r.blocked("second", "ads") {
		t.Error("the field the copy had lost arrives with the first poll")
	}
	r = newRig(t, dir, site)
	r.mgr.LoadDisk()
	before := r.c.Stats().LastSnapshot
	r.mgr.Poll(ctx)
	if r.c.Stats().LastSnapshot != before {
		t.Error("a whole copy is not asked for again")
	}
}
