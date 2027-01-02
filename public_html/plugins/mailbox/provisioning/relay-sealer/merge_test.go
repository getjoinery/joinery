package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

// The merge unit is the domain-claim enforcement point
// (specs/mailbox_relay_shared_fleet.md § Map sync): these tests build a fake
// shard tree, run runMerge() with env overrides (no postmap/reload), and
// assert validation, isolation, last-accepted fallback, and the derived
// Postfix maps.

type mergeFixture struct {
	home    string
	postfix string
	spool   string
}

func newMergeFixture(t *testing.T) *mergeFixture {
	t.Helper()
	root := t.TempDir()
	f := &mergeFixture{
		home:    filepath.Join(root, "opt"),
		postfix: filepath.Join(root, "postfix"),
		spool:   filepath.Join(root, "spool"),
	}
	for _, d := range []string{f.home, f.postfix, f.spool, filepath.Join(f.home, "tenants")} {
		if err := os.MkdirAll(d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	t.Setenv("JOINERY_RELAY_HOME", f.home)
	t.Setenv("JOINERY_RELAY_POSTFIX_DIR", f.postfix)
	t.Setenv("JOINERY_RELAY_SPOOL_ROOT", f.spool)
	t.Setenv("JOINERY_RELAY_MERGE_NO_RELOAD", "1")
	return f
}

func (f *mergeFixture) addTenant(t *testing.T, slug string, allowed []string) {
	t.Helper()
	tdir := filepath.Join(f.home, "tenants", slug)
	if err := os.MkdirAll(tdir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(tdir, "allowed_domains"),
		[]byte(strings.Join(allowed, "\n")+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(f.home, "home", slug, "fragments"), 0o755); err != nil {
		t.Fatal(err)
	}
}

func (f *mergeFixture) pushFragment(t *testing.T, slug string, frag mapFragment) {
	t.Helper()
	data, err := json.Marshal(frag)
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(f.home, "home", slug, "fragments", "fragment.json")
	if err := os.WriteFile(path, data, 0o644); err != nil {
		t.Fatal(err)
	}
}

func (f *mergeFixture) verdict(t *testing.T, slug string) mergeVerdict {
	t.Helper()
	data, err := os.ReadFile(filepath.Join(f.home, "tenants", slug, "merge_result.json"))
	if err != nil {
		t.Fatalf("verdict for %s: %v", slug, err)
	}
	var v mergeVerdict
	if err := json.Unmarshal(data, &v); err != nil {
		t.Fatalf("verdict for %s unparseable: %v", slug, err)
	}
	return v
}

func (f *mergeFixture) mergedMap(t *testing.T) *routingMap {
	t.Helper()
	m, err := loadRoutingMap(filepath.Join(f.home, "routing.json"))
	if err != nil {
		t.Fatalf("merged routing.json: %v", err)
	}
	return m
}

func (f *mergeFixture) postfixMap(t *testing.T, name string) string {
	t.Helper()
	data, err := os.ReadFile(filepath.Join(f.postfix, name))
	if err != nil {
		t.Fatalf("postfix map %s: %v", name, err)
	}
	return string(data)
}

func simpleFragment(slug, domain string) mapFragment {
	return mapFragment{
		FragmentFormat: 1,
		Tenant:         slug,
		Version:        1,
		// Every real fragment carries one (RelayMapExporter).
		TransportPublicKey: testPubKeyB64,
		Recipients: map[string]routingEntry{
			"info@" + domain: {Mode: modeStore, PublicKey: testPubKeyB64, KeyKind: keyKindTransport},
		},
		Domains: map[string]domainEntry{
			domain: {CatchAllMode: "none", RejectUnmatched: true},
		},
		ForwardingDomains: []string{"fwd." + domain},
	}
}

// A fixed valid X-Wing public key (base64url).
var testPubKeyB64 = testXWingKey

func TestMergeTwoTenantsIsolatedAndDerived(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	f.addTenant(t, "beta", []string{"beta.test"})
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
	f.pushFragment(t, "beta", simpleFragment("beta", "beta.test"))

	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}

	if v := f.verdict(t, "alpha"); v.Status != "ok" || !v.Installed {
		t.Fatalf("alpha verdict: %+v", v)
	}
	m := f.mergedMap(t)
	if len(m.Tenants) != 2 {
		t.Fatalf("expected 2 tenant blocks, got %d", len(m.Tenants))
	}
	if m.Tenants["alpha"].ForwardingDomains[0] != "fwd.alpha.test" || m.Tenants["beta"].ForwardingDomains[0] != "fwd.beta.test" {
		t.Fatal("per-tenant forwarding domains not preserved")
	}
	if got := m.Tenants["alpha"].SpoolDir; got != filepath.Join(f.spool, "alpha") {
		t.Fatalf("alpha spool dir = %q", got)
	}
	entry, ok := m.resolve("info@beta.test")
	if !ok || entry.Tenant != "beta" {
		t.Fatalf("beta recipient should resolve to tenant beta, got %+v ok=%v", entry, ok)
	}

	rd := f.postfixMap(t, "joinery-relay-domains")
	for _, want := range []string{"alpha.test\tOK", "beta.test\tOK", "fwd.alpha.test\tOK"} {
		if !strings.Contains(rd, want) {
			t.Fatalf("relay-domains missing %q:\n%s", want, rd)
		}
	}
	ra := f.postfixMap(t, "joinery-recipients")
	if !strings.Contains(ra, "info@alpha.test\tOK") || !strings.Contains(ra, "alpha.test\tREJECT") {
		t.Fatalf("recipient access wrong:\n%s", ra)
	}
	if !strings.Contains(ra, "postmaster@alpha.test\tOK") {
		t.Fatalf("a refusing domain must still accept postmaster (RFC 5321, the DMARC rua):\n%s", ra)
	}
	if entry, ok := m.postmasterFallback("postmaster@alpha.test"); !ok || entry.Mode != modeStore ||
		entry.KeyKind != keyKindTransport || entry.Tenant != "alpha" || entry.PublicKey != m.Tenants["alpha"].TransportPublicKey {
		t.Fatalf("postmaster on a refusing domain should store under alpha's transport key, got %+v ok=%v", entry, ok)
	}
	if _, ok := m.resolve("nobody@alpha.test"); ok {
		t.Fatal("an unknown address on a refusing domain must still not resolve")
	}
	srs := f.postfixMap(t, "joinery-srs")
	if !strings.Contains(srs, `/^SRS0=[^@]*@fwd\.beta\.test$/ OK`) {
		t.Fatalf("srs accept map wrong:\n%s", srs)
	}
}

// The cross-claim attack: tenant beta pushes a fragment naming alpha's domain.
// The fragment must be rejected WHOLE — beta contributes nothing, alpha's
// routing is untouched.
func TestMergeRejectsOutOfAllowlistDomainWhole(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	f.addTenant(t, "beta", []string{"beta.test"})
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))

	evil := simpleFragment("beta", "beta.test")
	evil.Domains["alpha.test"] = domainEntry{CatchAllMode: "store", PublicKey: testPubKeyB64, KeyKind: keyKindTransport}
	f.pushFragment(t, "beta", evil)

	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	v := f.verdict(t, "beta")
	if v.Status != "rejected" || !strings.Contains(v.Reason, "allowlist") {
		t.Fatalf("beta should be rejected on allowlist, got %+v", v)
	}
	m := f.mergedMap(t)
	if _, ok := m.Tenants["beta"]; ok {
		t.Fatal("rejected fragment must contribute NOTHING (no tenant block)")
	}
	if e, ok := m.Domains["alpha.test"]; !ok || e.Tenant != "alpha" {
		t.Fatalf("alpha.test must stay alpha's, got %+v ok=%v", e, ok)
	}
	if _, ok := m.Domains["beta.test"]; ok {
		t.Fatal("beta.test rides the rejected fragment and must be absent")
	}
}

// A rejected push must not erase working routing: the last ACCEPTED fragment
// keeps serving, and the verdict says so.
func TestMergeKeepsLastAcceptedOnRejectedPush(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
	if rc := runMerge(); rc != 0 {
		t.Fatal("first merge failed")
	}

	bad := simpleFragment("alpha", "alpha.test")
	bad.Version = 2
	bad.Domains["stolen.test"] = domainEntry{CatchAllMode: "store"}
	f.pushFragment(t, "alpha", bad)
	if rc := runMerge(); rc != 0 {
		t.Fatal("second merge failed")
	}

	v := f.verdict(t, "alpha")
	if v.Status != "rejected" || !strings.Contains(v.Reason, "keeping last accepted") {
		t.Fatalf("expected rejected-with-fallback verdict, got %+v", v)
	}
	if v.FragmentVersion != 1 {
		t.Fatalf("serving fragment should be v1, got %d", v.FragmentVersion)
	}
	m := f.mergedMap(t)
	if _, ok := m.Domains["alpha.test"]; !ok {
		t.Fatal("last accepted routing must keep serving")
	}
	if _, ok := m.Domains["stolen.test"]; ok {
		t.Fatal("rejected domain must not be installed")
	}
}

// The self-hosted fleet-of-one default: a "*" allowlist accepts any domain —
// there is no other tenant to claim against.
func TestMergeWildcardAllowlist(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "main", []string{"*"})
	f.pushFragment(t, "main", simpleFragment("main", "anything.example"))
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "main"); v.Status != "ok" {
		t.Fatalf("wildcard allowlist should accept, got %+v", v)
	}
}

// Duplicate claim with overlapping (wildcard) allowlists: deterministic —
// first slug in sorted order wins, the later fragment is rejected whole.
func TestMergeCrossTenantDuplicateClaim(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "aaa", []string{"*"})
	f.addTenant(t, "bbb", []string{"*"})
	f.pushFragment(t, "aaa", simpleFragment("aaa", "same.test"))
	f.pushFragment(t, "bbb", simpleFragment("bbb", "same.test"))
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "aaa"); v.Status != "ok" {
		t.Fatalf("aaa should win the claim, got %+v", v)
	}
	v := f.verdict(t, "bbb")
	if v.Status != "rejected" || !strings.Contains(v.Reason, "claimed by another tenant") {
		t.Fatalf("bbb should be rejected as duplicate claim, got %+v", v)
	}
}

// A fragment whose tenant field does not match its account slug is rejected —
// the pushing account cannot impersonate another tenant.
func TestMergeRejectsTenantMismatchAndSymlink(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	frag := simpleFragment("other", "alpha.test")
	f.pushFragment(t, "alpha", frag)
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "alpha"); v.Status != "rejected" || !strings.Contains(v.Reason, "does not match") {
		t.Fatalf("tenant mismatch should reject, got %+v", v)
	}

	// Symlinked fragment (drop area is tenant-writable; merge runs as root):
	// must be refused without reading the target.
	fragPath := filepath.Join(f.home, "home", "alpha", "fragments", "fragment.json")
	os.Remove(fragPath)
	secret := filepath.Join(f.home, "secret.txt")
	if err := os.WriteFile(secret, []byte("root-only"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(secret, fragPath); err != nil {
		t.Fatal(err)
	}
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "alpha"); v.Status != "rejected" || !strings.Contains(v.Reason, "regular file") {
		t.Fatalf("symlink fragment should reject, got %+v", v)
	}
}

// A relay only stores. A fragment that asks it to forward, by a recipient's mode
// or a domain's catch-all, is refused whole, and the last accepted map serves on.
func TestMergeRefusesForwardInstructions(t *testing.T) {
	for name, change := range map[string]func(*mapFragment){
		"recipient forward": func(f *mapFragment) {
			f.Recipients["info@alpha.test"] = routingEntry{Mode: "forward", PublicKey: testPubKeyB64}
		},
		"recipient forward_and_store": func(f *mapFragment) {
			f.Recipients["info@alpha.test"] = routingEntry{Mode: "forward_and_store", PublicKey: testPubKeyB64}
		},
		"recipient with no mode": func(f *mapFragment) { f.Recipients["info@alpha.test"] = routingEntry{PublicKey: testPubKeyB64} },
		"catch-all forward": func(f *mapFragment) {
			f.Domains["alpha.test"] = domainEntry{CatchAllMode: "forward", RejectUnmatched: true}
		},
	} {
		t.Run(name, func(t *testing.T) {
			f := newMergeFixture(t)
			f.addTenant(t, "alpha", []string{"alpha.test"})
			f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
			if rc := runMerge(); rc != 0 {
				t.Fatalf("runMerge rc=%d", rc)
			}
			bad := simpleFragment("alpha", "alpha.test")
			bad.Version = 2
			change(&bad)
			f.pushFragment(t, "alpha", bad)
			if rc := runMerge(); rc != 0 {
				t.Fatalf("runMerge rc=%d", rc)
			}
			v := f.verdict(t, "alpha")
			if v.Status != "rejected" || !strings.Contains(v.Reason, "only stores mail") || v.FragmentVersion != 1 {
				t.Fatalf("a forward instruction should be refused and v1 kept, got %+v", v)
			}
			if entry, ok := f.mergedMap(t).resolve("info@alpha.test"); !ok || entry.Mode != modeStore {
				t.Fatalf("the last accepted map should serve on, got %+v ok=%v", entry, ok)
			}
		})
	}
}

// A map accepted before the relay stopped forwarding, pushed again unchanged,
// keeps the tenant's stored mail flowing, and what it does not store is told to
// try again at RCPT, so it waits at the sender. The sealer defers it too, for the
// seconds before the maps say so.
func TestMergeServesAnOldForwardingMap(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test", "beta.test"})
	old := simpleFragment("alpha", "alpha.test")
	old.Recipients["fwd@alpha.test"] = routingEntry{Mode: "forward"}
	old.Recipients["tag@alpha.test"] = routingEntry{Mode: "forward", AcceptsTag: true}
	old.Domains["beta.test"] = domainEntry{CatchAllMode: "forward", RejectUnmatched: true}
	f.pushFragment(t, "alpha", old)
	data, _ := json.Marshal(old)
	if err := os.WriteFile(filepath.Join(f.home, "tenants", "alpha", "fragment.accepted.json"), data, 0o600); err != nil {
		t.Fatal(err)
	}
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "alpha"); v.Status != "rejected" || !strings.Contains(v.Reason, "keeping last accepted") {
		t.Fatalf("the push is refused and the accepted map kept, got %+v", v)
	}
	if got := f.postfixMap(t, "joinery-relay-domains"); !strings.Contains(got, "alpha.test") || !strings.Contains(got, "beta.test") {
		t.Fatalf("the tenant's domains must stay the relay's:\n%s", got)
	}
	got := f.postfixMap(t, "joinery-recipients")
	for _, line := range []string{"info@alpha.test\tOK", "fwd@alpha.test\t" + notStoredReply, "beta.test\t" + notStoredReply} {
		if !strings.Contains("\n"+got, "\n"+line+"\n") {
			t.Errorf("the recipients map lacks %q:\n%s", line, got)
		}
	}
	if got := f.postfixMap(t, "joinery-srs"); !strings.Contains(got, "$/ "+notStoredReply) {
		t.Errorf("a sub-address of a recipient that is not stored must wait too:\n%s", got)
	}
	t.Setenv("JOINERY_RELAY_ROUTING", filepath.Join(f.home, "routing.json"))
	for addr, want := range map[string]int{"info@alpha.test": exitOK, "fwd@alpha.test": exitTempFail, "anyone@beta.test": exitTempFail} {
		if got := deliverForTest(t, addr); got != want {
			t.Errorf("%s: exit %d, want %d", addr, got, want)
		}
	}
	if got, _ := filepath.Glob(filepath.Join(f.spool, "alpha", "*.seal")); len(got) != 1 {
		t.Fatalf("only the stored recipient's message is spooled, got %v", got)
	}
}

// deliverForTest runs the sealer as Postfix's pipe does: the recipient as its
// argument, the message on stdin.
func deliverForTest(t *testing.T, recipient string) int {
	t.Helper()
	msg := filepath.Join(t.TempDir(), "msg")
	if err := os.WriteFile(msg, []byte("From: a@b.test\r\nSubject: x\r\n\r\nbody\r\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	in, err := os.Open(msg)
	if err != nil {
		t.Fatal(err)
	}
	defer in.Close()
	args, stdin := os.Args, os.Stdin
	defer func() { os.Args, os.Stdin = args, stdin }()
	os.Args, os.Stdin = []string{"relay-sealer", recipient, "a@b.test"}, in
	return run()
}

// Every name of a map becomes a line of a table all tenants share: a push with a
// name that is no plain address or domain is refused whole.
func TestMergeTakesPlainNamesOnly(t *testing.T) {
	store := routingEntry{Mode: modeStore, PublicKey: testPubKeyB64, KeyKind: keyKindTransport}
	reject := domainEntry{CatchAllMode: "none", RejectUnmatched: true}
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	good := simpleFragment("alpha", "alpha.test")
	good.Recipients["Two.Words-and_more@Alpha.test"] = store
	good.ForwardingDomains = []string{" FWD.alpha.test "}
	f.pushFragment(t, "alpha", good)
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "alpha"); v.Status != "ok" {
		t.Fatalf("plain names are taken, in any case, got %+v", v)
	}
	tables := []string{"joinery-relay-domains", "joinery-recipients", "joinery-transport", "joinery-srs"}
	before := map[string]string{}
	for _, name := range tables {
		before[name] = f.postfixMap(t, name)
	}
	if got := before["joinery-recipients"]; !strings.Contains(got, "two.words-and_more@alpha.test\tOK\n") {
		t.Fatalf("written in lower case:\n%s", got)
	}
	if got := before["joinery-srs"]; !strings.Contains(got, `@fwd\.alpha\.test$/ OK`) {
		t.Fatalf("the forwarding domain is written as it was checked:\n%s", got)
	}

	bad := map[string]func(*mapFragment){
		"an empty local part":      func(m *mapFragment) { m.Recipients["@alpha.test"] = store },
		"two @":                    func(m *mapFragment) { m.Recipients["a@b@alpha.test"] = store },
		"a domain with a space":    func(m *mapFragment) { m.Domains["a alpha.test"] = reject },
		"a forwarding line":        func(m *mapFragment) { m.ForwardingDomains = []string{"fwd\n.alpha.test"} },
		"a recipient's odd domain": func(m *mapFragment) { m.Recipients["a@b_c.alpha.test"] = store },
	}
	for _, c := range []string{" ", "\t", "\n", "\r", "+", "/", ":", "#", "$", "ü"} {
		c := c
		bad["a local part with "+strconv.Quote(c)] = func(m *mapFragment) { m.Recipients["a"+c+"b@alpha.test"] = store }
	}
	for what, change := range bad {
		push := simpleFragment("alpha", "alpha.test")
		push.Version = 2
		change(&push)
		f.pushFragment(t, "alpha", push)
		if rc := runMerge(); rc != 0 {
			t.Fatalf("%s: runMerge rc=%d", what, rc)
		}
		if v := f.verdict(t, "alpha"); v.Status != "rejected" || v.FragmentVersion != 1 {
			t.Errorf("%s: refused, and the map before it stays, got %+v", what, v)
		}
		for _, name := range tables {
			if got := f.postfixMap(t, name); got != before[name] {
				t.Errorf("%s: %s changed:\n%s", what, name, got)
			}
		}
	}
}

// A map taken before that rule goes on without such a name, so the tenant's
// other addresses go on receiving.
func TestMergeServesAnAcceptedMapWithoutItsOddNames(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	want := f.postfixMap(t, "joinery-recipients")

	old := simpleFragment("alpha", "alpha.test")
	old.Recipients["a b@alpha.test"] = old.Recipients["info@alpha.test"]
	old.Domains["c\td.alpha.test"] = old.Domains["alpha.test"]
	old.ForwardingDomains = append(old.ForwardingDomains, "e f.alpha.test")
	data, _ := json.Marshal(old)
	if err := os.WriteFile(filepath.Join(f.home, "tenants", "alpha", "fragment.accepted.json"), data, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(filepath.Join(f.home, "home", "alpha", "fragments", "fragment.json")); err != nil {
		t.Fatal(err)
	}
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	if v := f.verdict(t, "alpha"); v.Status != "ok" {
		t.Fatalf("the map serves on, got %+v", v)
	}
	if got := f.postfixMap(t, "joinery-recipients"); got != want {
		t.Fatalf("with its plain names only:\n%s\nwant:\n%s", got, want)
	}
}

// The writer of a table holds to one line a rule whatever it is handed.
func TestJoinSortedUniqueKeepsOneRuleALine(t *testing.T) {
	if got := joinSortedUnique([]string{"b\tOK", "a\tOK", "b\tOK", "c\nd\tOK", "e\tf\tOK"}); got != "a\tOK\nb\tOK\n" {
		t.Fatalf("got %q", got)
	}
	if got := joinSortedUnique([]string{"c\nd"}) + joinSortedUnique(nil); got != "" {
		t.Fatalf("got %q", got)
	}
}

// Limits are shard policy: stamped from the root-owned limits.json, and a
// fragment attempting to set its own limits is ignored (the fragment schema
// has no limit fields — this asserts the merged block carries the root file).
func TestMergeStampsRootOwnedLimits(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	limits := tenantLimits{SpoolMaxMiB: 100, SpoolMaxEntries: 500}
	data, _ := json.Marshal(limits)
	if err := os.WriteFile(filepath.Join(f.home, "tenants", "alpha", "limits.json"), data, 0o644); err != nil {
		t.Fatal(err)
	}
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
	if rc := runMerge(); rc != 0 {
		t.Fatalf("runMerge rc=%d", rc)
	}
	tc := f.mergedMap(t).Tenants["alpha"]
	if tc.SpoolMaxMiB != 100 || tc.SpoolMaxEntries != 500 {
		t.Fatalf("limits not stamped from root-owned file: %+v", tc)
	}
}

// Unchanged input → unchanged output → no reinstall (the reload-skip contract).
func TestMergeIdempotent(t *testing.T) {
	f := newMergeFixture(t)
	f.addTenant(t, "alpha", []string{"alpha.test"})
	f.pushFragment(t, "alpha", simpleFragment("alpha", "alpha.test"))
	if rc := runMerge(); rc != 0 {
		t.Fatal("first merge failed")
	}
	if v := f.verdict(t, "alpha"); !v.Changed {
		t.Fatalf("first merge should report changed, got %+v", v)
	}
	if rc := runMerge(); rc != 0 {
		t.Fatal("second merge failed")
	}
	if v := f.verdict(t, "alpha"); v.Changed {
		t.Fatalf("second merge should report unchanged, got %+v", v)
	}
}
