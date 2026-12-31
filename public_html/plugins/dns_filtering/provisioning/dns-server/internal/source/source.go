// Package source keeps the in-memory cache filled from the Joinery sites
// this server filters for: each site's snapshot (devices, blocks, rules and
// the blocklist sources), and the blocklists those sources name.
//
//   - Every interval, each site is asked for its snapshot with the version
//     already held; an unchanged site costs one small answer. A site that
//     fails keeps its last snapshot, and the others still update.
//   - Every blocklist URL is downloaded on its own, one at a time, when it is
//     missing or older than the refresh age, and swapped in alone. A URL that
//     fails, or parses to too few domains, keeps its previous list. A list
//     published at more than one address is tried at each.
//   - When a source names other URLs, the category stays blocked from the
//     lists it had until every new one has loaded (settleLocked).
//   - Every good snapshot and list is written to disk (internal/store) and
//     read back at startup, so a restarted server filters from its first
//     query while the sites are unreachable.
package source

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"sort"
	"strings"
	"sync"
	"time"

	"scrolldaddy-dns/internal/blocklist"
	"scrolldaddy-dns/internal/logger"
	"scrolldaddy-dns/internal/ruleset"
	"scrolldaddy-dns/internal/snapshot"
	"scrolldaddy-dns/internal/store"
)

// Options configures a Manager.
type Options struct {
	Sites      []snapshot.Site
	Client     *snapshot.Client
	ListClient *http.Client
	Store      *store.Store
	Cache      *ruleset.Cache
	Interval   time.Duration // snapshot poll interval
	Refresh    time.Duration // blocklist refresh age
	UserAgent  string
}

type siteState struct {
	site    snapshot.Site
	snap    *snapshot.Snapshot
	lastOK  time.Time
	lastErr string
}

type listState struct {
	loaded    bool      // a set is in the cache
	attempted bool      // downloaded (or tried) in this process
	fetched   time.Time // when the loaded set was downloaded
	since     time.Time // when this process first held the URL
	lastErr   string
}

// Manager fills the cache and reports on its sources.
type Manager struct {
	opt Options

	mu        sync.Mutex
	sites     []*siteState
	lists     map[string]*listState
	wanted    map[string][]string      // category -> the URLs the sources name
	inForce   map[string]store.InForce // category -> what it is blocked from now (settleLocked)
	mirrors   map[string][]string      // URL -> the other addresses its list is published at
	skip      map[string]bool
	started   time.Time
	wakeLists chan struct{}
	ready     sync.Once
}

// New returns a manager for the given sites.
func New(opt Options) *Manager {
	m := &Manager{
		opt:       opt,
		lists:     map[string]*listState{},
		skip:      map[string]bool{},
		wakeLists: make(chan struct{}, 1),
		started:   time.Now(),
	}
	for _, s := range opt.Sites {
		m.sites = append(m.sites, &siteState{site: s})
	}
	return m
}

// LoadDisk fills the cache from the last good copies: every site's snapshot,
// then every list the sources name. It reports how many sites had a snapshot.
func (m *Manager) LoadDisk() int {
	loaded := 0
	m.mu.Lock()
	for _, st := range m.sites {
		snap, _, err := m.opt.Store.LoadSnapshot(st.site.Base)
		if err != nil {
			if err != store.ErrAbsent {
				logger.Warn("%s: %v", st.site.Host(), err)
			}
			continue
		}
		st.snap = snap
		loaded++
	}
	m.applyLocked()
	urls := m.wantedURLsLocked()
	m.mu.Unlock()
	m.loadLists(urls)

	// Stopped between a changed address and its first download: the lists
	// the category had until then are on disk under their old addresses.
	m.mu.Lock()
	before := m.opt.Store.LoadInForce()
	var held []string
	for cat, urls := range m.wanted {
		if len(m.awaitedLocked(before[cat], urls)) == 0 {
			continue
		}
		for _, u := range append(append([]string(nil), before[cat].URLs...), before[cat].Old...) {
			if !contains(urls, u) && !contains(held, u) {
				held = append(held, u)
			}
		}
	}
	m.mu.Unlock()
	m.loadLists(held)

	m.mu.Lock()
	defer m.mu.Unlock()
	m.inForce = before
	m.settleLocked()

	// A cached snapshot was written by a run that went on to try every list
	// it names (a prime always does). So with every site on disk, a list with
	// no cached copy is one that has already failed: it must not hold a
	// restarted server in passthrough while it is tried again.
	if loaded == len(m.sites) {
		for _, ls := range m.lists {
			if !ls.loaded {
				ls.attempted = true
			}
		}
	}
	return loaded
}

// loadLists reads the given lists' last good copies from disk.
func (m *Manager) loadLists(urls []string) {
	for _, u := range urls {
		set, fetched, err := m.opt.Store.LoadList(u)
		if err != nil {
			if err != store.ErrAbsent {
				logger.Warn("%v", err)
			}
			continue
		}
		m.mu.Lock()
		m.opt.Cache.SetList(u, set)
		ls := m.listLocked(u)
		ls.loaded, ls.fetched = true, fetched
		m.mu.Unlock()
	}
}

// applyLocked pushes the held snapshots into the cache and reads what their
// sources name: each category's URLs, each URL's other addresses, and the
// names never blocked. settleLocked puts the categories into force. Callers
// hold m.mu.
func (m *Manager) applyLocked() {
	snaps := make([]*snapshot.Snapshot, 0, len(m.sites))
	categories := map[string][]string{}
	mirrors := map[string][]string{}
	skip := map[string]bool{}
	for _, st := range m.sites {
		if st.snap == nil {
			continue
		}
		snaps = append(snaps, st.snap)
		merge(categories, st.snap.BlocklistSources.Categories)
		merge(mirrors, st.snap.BlocklistSources.Mirrors)
		for k := range blocklist.SkipSet(st.snap.BlocklistSources.SkipDomains) {
			skip[k] = true
		}
	}
	devices, blocks := m.opt.Cache.ApplySnapshots(snaps)
	m.wanted, m.mirrors, m.skip = categories, mirrors, skip
	logger.Info("snapshot applied: %d devices, %d blocks, %d categories from %d site(s)", devices, blocks, len(categories), len(snaps))
}

// merge adds each key's values in from to into, once each.
func merge(into, from map[string][]string) {
	for k, values := range from {
		for _, v := range values {
			if !contains(into[k], v) {
				into[k] = append(into[k], v)
			}
		}
	}
}

// settleLocked puts into force what each category is blocked from: the URLs
// its sources name, and, until every URL that is new to it has loaded once,
// the lists it was blocked from before. A source moved to an address that
// does not answer yet therefore unblocks nothing. A category no site names any
// more goes at once, and so does every list nothing is blocked from. Run after
// the sources change and after a list loads. Callers hold m.mu.
func (m *Manager) settleLocked() {
	inForce := make(map[string]store.InForce, len(m.wanted))
	categories := make(map[string][]string, len(m.wanted))
	named := map[string]bool{}
	for cat, urls := range m.wanted {
		before := m.inForce[cat]
		now := store.InForce{URLs: urls}
		if until := m.awaitedLocked(before, urls); len(until) > 0 {
			for _, u := range append(append([]string(nil), before.URLs...), before.Old...) {
				if ls, ok := m.lists[u]; ok && ls.loaded && !contains(urls, u) && !contains(now.Old, u) {
					now.Old = append(now.Old, u)
				}
			}
			if len(now.Old) > 0 {
				now.Until = until
			}
		}
		if len(before.Old) == 0 && len(now.Old) > 0 {
			logger.Warn("category %s: still blocked from its old lists until its new ones load: %s", cat, strings.Join(now.Until, ", "))
		} else if len(before.Old) > 0 && len(now.Old) == 0 {
			logger.Info("category %s: its new lists are in, its old ones are dropped", cat)
		}
		inForce[cat] = now
		categories[cat] = append(append([]string(nil), urls...), now.Old...)
		for _, u := range categories[cat] {
			named[u] = true
		}
	}
	for u := range m.lists {
		if !named[u] {
			delete(m.lists, u)
		}
	}
	for u := range named {
		m.listLocked(u)
	}
	m.opt.Cache.SetCategories(categories)
	if !reflect.DeepEqual(m.inForce, inForce) {
		if err := m.opt.Store.SaveInForce(inForce); err != nil {
			logger.Warn("recording the lists in force failed: %v", err)
		}
	}
	m.inForce = inForce
}

// awaitedLocked is which of a category's URLs are new to it and have not
// loaded yet. A URL it already had that has never loaded is not awaited: it
// may never load, and would hold on to the old lists for ever.
func (m *Manager) awaitedLocked(before store.InForce, urls []string) []string {
	var awaited []string
	for _, u := range urls {
		if ls, ok := m.lists[u]; ok && ls.loaded {
			continue
		}
		if !contains(before.URLs, u) || contains(before.Until, u) {
			awaited = append(awaited, u)
		}
	}
	return awaited
}

// wantedURLsLocked is every URL the sources name, sorted.
func (m *Manager) wantedURLsLocked() []string {
	var urls []string
	for _, list := range m.wanted {
		for _, u := range list {
			if !contains(urls, u) {
				urls = append(urls, u)
			}
		}
	}
	sort.Strings(urls)
	return urls
}

func (m *Manager) listLocked(url string) *listState {
	ls, ok := m.lists[url]
	if !ok {
		ls = &listState{since: time.Now()}
		m.lists[url] = ls
	}
	return ls
}

// Poll asks every site for its snapshot once. It returns an error naming
// each site that failed; the others are still applied.
func (m *Manager) Poll(ctx context.Context) error {
	m.mu.Lock()
	type job struct {
		st      *siteState
		version string
	}
	jobs := make([]job, 0, len(m.sites))
	for _, st := range m.sites {
		v := ""
		if st.snap != nil && len(st.snap.Raw) > 0 { // else ask for the whole answer (store.siteFile)
			v = st.snap.Version
		}
		jobs = append(jobs, job{st, v})
	}
	m.mu.Unlock()

	var failures []string
	changed := false
	for _, j := range jobs {
		res, err := m.opt.Client.Fetch(ctx, j.st.site, j.version)
		now := time.Now()
		m.mu.Lock()
		if err != nil {
			j.st.lastErr = err.Error()
			m.mu.Unlock()
			failures = append(failures, fmt.Sprintf("%s: %v", j.st.site.Host(), err))
			logger.Error("snapshot from %s failed: %v — keeping its last copy", j.st.site.Host(), err)
			continue
		}
		j.st.lastOK, j.st.lastErr = now, ""
		if !res.Unchanged {
			j.st.snap = res.Snapshot
			changed = true
		}
		m.mu.Unlock()
		if !res.Unchanged {
			if err := m.opt.Store.SaveSnapshot(j.st.site.Base, res.Snapshot, now); err != nil {
				logger.Warn("caching the snapshot from %s failed: %v", j.st.site.Host(), err)
			}
		}
	}

	if changed {
		m.mu.Lock()
		m.applyLocked()
		m.settleLocked()
		pending := false
		for _, ls := range m.lists {
			if !ls.loaded && !ls.attempted {
				pending = true
			}
		}
		m.mu.Unlock()
		if pending {
			select {
			case m.wakeLists <- struct{}{}:
			default:
			}
		}
	}

	if len(failures) > 0 {
		return fmt.Errorf("%s", strings.Join(failures, "; "))
	}
	return nil
}

// RefreshLists downloads every list that is missing or older than the
// refresh age, one URL at a time, the missing ones first: once a category's
// new lists are in, the ones it had before are dropped and not downloaded. A
// failure keeps the URL's previous list. It returns the URLs that still have
// no list at all.
func (m *Manager) RefreshLists(ctx context.Context) []string {
	m.mu.Lock()
	var due, old []string
	for u, ls := range m.lists {
		if !ls.loaded {
			due = append(due, u)
		} else if time.Since(ls.fetched) >= m.opt.Refresh {
			old = append(old, u)
		}
	}
	m.mu.Unlock()
	sort.Strings(due)
	sort.Strings(old)

	for _, u := range append(due, old...) {
		if ctx.Err() != nil {
			break
		}
		m.mu.Lock()
		_, still := m.lists[u]
		mirrors, skip := m.mirrors[u], m.skip
		m.mu.Unlock()
		if !still { // nothing is blocked from it any more
			continue
		}
		set, err := m.download(ctx, u, mirrors, skip)
		now := time.Now()
		m.mu.Lock()
		ls, still := m.lists[u]
		if !still {
			m.mu.Unlock()
			continue
		}
		ls.attempted = true
		if err != nil {
			ls.lastErr = err.Error()
			kept := "no previous list"
			if ls.loaded {
				kept = "keeping the previous list"
			}
			m.mu.Unlock()
			logger.Error("blocklist %s: %v — %s", u, err, kept)
			continue
		}
		ls.loaded, ls.fetched, ls.lastErr = true, now, ""
		// In before the category's old lists go out.
		m.opt.Cache.SetList(u, set)
		m.settleLocked()
		m.mu.Unlock()

		logger.Info("blocklist %s: %d domains", u, len(set))
		if err := m.opt.Store.SaveList(u, set, now); err != nil {
			logger.Warn("caching blocklist %s failed: %v", u, err)
		}
	}
	return m.Missing()
}

// download fetches one list from its URL, or, when that fails, from the first
// of its other addresses that answers with it.
func (m *Manager) download(ctx context.Context, url string, mirrors []string, skip map[string]bool) (map[string]bool, error) {
	var failed []string
	for _, from := range append([]string{url}, mirrors...) {
		set, err := blocklist.Download(ctx, m.opt.ListClient, from, m.opt.UserAgent, skip)
		if err == nil {
			if from != url {
				logger.Warn("blocklist %s: taken from %s (%s)", url, from, strings.Join(failed, "; "))
			}
			return set, nil
		}
		if from == url {
			failed = append(failed, err.Error())
		} else {
			failed = append(failed, fmt.Sprintf("%s: %v", from, err))
		}
	}
	return nil, errors.New(strings.Join(failed, "; "))
}

// Missing lists the blocklist URLs with no list loaded.
func (m *Manager) Missing() []string {
	m.mu.Lock()
	defer m.mu.Unlock()
	var out []string
	for u, ls := range m.lists {
		if !ls.loaded {
			out = append(out, u)
		}
	}
	sort.Strings(out)
	return out
}

// Ready reports whether there is enough to filter with: a snapshot from
// every site, and every list either loaded or tried in this process. A URL
// that has never succeeded is left empty rather than holding every query in
// passthrough; Health names it.
func (m *Manager) Ready() bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, st := range m.sites {
		if st.snap == nil {
			return false
		}
	}
	for _, ls := range m.lists {
		if !ls.loaded && !ls.attempted {
			return false
		}
	}
	return true
}

// staleAfter is how old a list may be before /health calls it stale: three
// refreshes missed, and never less than three days.
const staleAfter = 3 * 24 * time.Hour

// staleLocked counts the lists with no copy from the last staleAfter, and
// names the categories blocked from them. A list never downloaded counts from
// when this process first held it. An old list kept until a new address
// answers is not counted: the new one is.
func (m *Manager) staleLocked() (int, []string) {
	limit := staleAfter
	if l := 3 * m.opt.Refresh; l > limit {
		limit = l
	}
	urls := map[string]bool{}
	categories := []string{}
	for cat, list := range m.wanted {
		stale := false
		for _, u := range list {
			ls := m.lists[u]
			if ls == nil {
				continue
			}
			from := ls.since
			if ls.loaded {
				from = ls.fetched
			}
			if time.Since(from) > limit {
				urls[u], stale = true, true
			}
		}
		if stale {
			categories = append(categories, cat)
		}
	}
	sort.Strings(categories)
	return len(urls), categories
}

// SiteHealth is one site's line in /health. It names the host only.
type SiteHealth struct {
	Host   string `json:"host"`
	OK     bool   `json:"ok"`
	LastOK string `json:"last_ok"`
}

// Health is the sources' part of /health.
type Health struct {
	SourceOK          bool         `json:"source_ok"`
	Sources           []SiteHealth `json:"sources"`
	BlocklistsMissing []string     `json:"blocklists_missing"`

	// SourceDownSince is when the first site that is not ok now last
	// answered (this process's start when it never has); zero when all are.
	SourceDownSince time.Time `json:"source_down_since"`
	// BlocklistsStale counts the lists not downloaded for days, and
	// StaleCategories names what is blocked from them.
	BlocklistsStale int      `json:"blocklists_stale"`
	StaleCategories []string `json:"stale_categories"`
}

// Health reports each site as ok when it answered within three intervals.
func (m *Manager) Health() Health {
	m.mu.Lock()
	h := Health{SourceOK: true, Sources: []SiteHealth{}, BlocklistsMissing: []string{}}
	for _, st := range m.sites {
		ok := !st.lastOK.IsZero() && time.Since(st.lastOK) <= 3*m.opt.Interval
		last := ""
		if !st.lastOK.IsZero() {
			last = st.lastOK.UTC().Format(time.RFC3339)
		}
		h.Sources = append(h.Sources, SiteHealth{Host: st.site.Host(), OK: ok, LastOK: last})
		if !ok {
			h.SourceOK = false
			since := st.lastOK
			if since.IsZero() {
				since = m.started
			}
			if h.SourceDownSince.IsZero() || since.Before(h.SourceDownSince) {
				h.SourceDownSince = since
			}
		}
	}
	h.BlocklistsStale, h.StaleCategories = m.staleLocked()
	m.mu.Unlock()
	h.BlocklistsMissing = append(h.BlocklistsMissing, m.Missing()...)
	return h
}

// Logged names every device whose queries are logged, by resolver UID. ok is
// false unless each site answered its last poll: a site that did not may have
// devices this process does not know of, and theirs must not pass for deleted.
func (m *Manager) Logged() (uids map[string]bool, ok bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	uids = map[string]bool{}
	for _, st := range m.sites {
		if st.snap == nil || st.lastOK.IsZero() || st.lastErr != "" {
			return nil, false
		}
		for _, d := range st.snap.Devices {
			if d.LogQueries {
				uids[d.UID] = true
			}
		}
	}
	return uids, len(m.sites) > 0
}

// Run keeps the cache fresh until ctx ends: it polls the sites every
// interval (and whenever trigger fires), and refreshes lists when a poll
// names new ones and hourly otherwise. onReady runs once, the first time
// Ready() holds, when it did not already hold at the start.
func (m *Manager) Run(ctx context.Context, trigger <-chan struct{}, onReady func()) {
	if m.Ready() {
		m.ready.Do(func() {})
	}
	check := func() {
		if m.Ready() {
			m.ready.Do(func() {
				if onReady != nil {
					onReady()
				}
			})
		}
	}

	go func() {
		ticker := time.NewTicker(time.Hour)
		defer ticker.Stop()
		for {
			m.RefreshLists(ctx)
			check()
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
			case <-m.wakeLists:
			}
		}
	}()

	ticker := time.NewTicker(m.opt.Interval)
	defer ticker.Stop()
	for {
		m.Poll(ctx)
		check()
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		case <-trigger:
			logger.Info("on-demand snapshot fetch")
		}
	}
}

// primePause is how long Prime waits before it asks the sites again.
var primePause = 5 * time.Second

// Prime fills the disk cache and exits: every site's snapshot, and every
// list that is missing or old. It fails when a site does not answer three
// times, so one lost connection stops no update, or when a list has never been downloaded and its category has no earlier list to go
// on with, unless allowMissing. An update runs it before a new version goes
// into service.
func (m *Manager) Prime(ctx context.Context, allowMissing bool) error {
	m.LoadDisk()
	for try := 1; ; try++ {
		err := m.Poll(ctx)
		if err == nil {
			break
		}
		if try == 3 || ctx.Err() != nil {
			return fmt.Errorf("a site did not answer: %w", err)
		}
		time.Sleep(primePause)
	}
	missing := m.RefreshLists(ctx)
	if bare := m.uncovered(); len(bare) > 0 && !allowMissing {
		return fmt.Errorf("no list has ever been downloaded from: %s (run with --allow-missing to go ahead without them)", strings.Join(bare, ", "))
	}
	for _, u := range missing {
		logger.Warn("going ahead with no list from %s", u)
	}
	return nil
}

// uncovered lists the missing URLs whose category is not blocked from its old
// lists in the meantime.
func (m *Manager) uncovered() []string {
	m.mu.Lock()
	defer m.mu.Unlock()
	var bare []string
	for _, f := range m.inForce {
		for _, u := range f.URLs {
			if ls := m.lists[u]; (ls == nil || !ls.loaded) && !contains(f.Until, u) && !contains(bare, u) {
				bare = append(bare, u)
			}
		}
	}
	sort.Strings(bare)
	return bare
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}
