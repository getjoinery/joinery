package main

import (
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// TestSealRoundTripInProcess seals to a fresh X-Wing key and confirms the
// wire string opens with the seed — a fast in-process guard. The authoritative
// wire-compatibility check against PHP SealedBox lives in roundtrip_test.sh.
func TestSealRoundTripInProcess(t *testing.T) {
	seed := make([]byte, 32)
	if _, err := rand.Read(seed); err != nil {
		t.Fatalf("seed: %v", err)
	}
	pub, err := xwingPublicKey(seed)
	if err != nil {
		t.Fatalf("xwingPublicKey: %v", err)
	}
	pubB64 := base64.RawURLEncoding.EncodeToString(pub)

	msg := []byte("From: a@example.com\r\nSubject: hi\r\n\r\nbody\r\n")
	wire, err := sealToPublicKey(msg, pubB64)
	if err != nil {
		t.Fatalf("sealToPublicKey: %v", err)
	}
	if !strings.HasPrefix(wire, sealWirePrefixV2) {
		t.Fatalf("wire missing prefix: %q", wire)
	}
	sealed, err := base64.RawURLEncoding.DecodeString(strings.TrimPrefix(wire, sealWirePrefixV2))
	if err != nil {
		t.Fatalf("decode wire: %v", err)
	}
	opened, err := openV2(sealed, seed, v2ScopeDEK)
	if err != nil {
		t.Fatalf("openV2: %v", err)
	}
	if string(opened) != string(msg) {
		t.Fatalf("round trip mismatch: got %q", opened)
	}
}

// A key of any length but X-Wing's is malformed, a 32-byte X25519 key included:
// nothing is ever sealed to one.
func TestDecodePublicKeyRejectsWrongLength(t *testing.T) {
	if _, err := decodePublicKey(base64.RawURLEncoding.EncodeToString([]byte("short"))); err == nil {
		t.Fatal("expected error for short key")
	}
	x25519 := base64.RawURLEncoding.EncodeToString(make([]byte, 32))
	if _, err := decodePublicKey(x25519); err == nil {
		t.Fatal("a 32-byte X25519 key must be refused as malformed")
	}
	if _, err := sealToPublicKey([]byte("m"), x25519); err == nil {
		t.Fatal("sealing to a 32-byte key must fail")
	}
}

// TestExtractMetaCollectsAllAuthResultsInOrder guards Fix 2: a sender who embeds
// a forged Authentication-Results (same authserv-id) lower in the header block
// must not shadow the milter-stamped one. extractMeta must return EVERY A-R in
// document order, with the milter (top) entry first.
func TestExtractMetaCollectsAllAuthResultsInOrder(t *testing.T) {
	raw := []byte(
		"Authentication-Results: mx.example.com; spf=pass; dkim=pass; dmarc=pass\r\n" + // milter, top
			"Received: from somewhere\r\n" +
			"From: attacker@evil.test\r\n" +
			"Authentication-Results: mx.example.com; spf=fail; dkim=fail; dmarc=fail\r\n" + // forged, lower
			"Subject: hi\r\n" +
			"\r\nbody\r\n")
	_, authResults := extractMeta(raw)
	if len(authResults) != 2 {
		t.Fatalf("expected 2 Authentication-Results, got %d: %v", len(authResults), authResults)
	}
	if !strings.Contains(authResults[0], "spf=pass") {
		t.Fatalf("first (milter) A-R should be the pass line, got %q", authResults[0])
	}
	if !strings.Contains(authResults[1], "spf=fail") {
		t.Fatalf("second (forged) A-R should be the fail line, got %q", authResults[1])
	}
}

func TestResolveCatchAllStore(t *testing.T) {
	m := &routingMap{
		Version:    1,
		Recipients: map[string]routingEntry{},
		Domains: map[string]domainEntry{
			"example.com": {
				CatchAllMode:    modeStore,
				RejectUnmatched: true,
				PublicKey:       "pk",
				KeyKind:         keyKindTransport,
			},
		},
	}
	entry, ok := m.resolve("anyone@example.com")
	if !ok || entry.Mode != modeStore || entry.PublicKey != "pk" {
		t.Fatalf("catch-all store resolve wrong: %+v ok=%v", entry, ok)
	}
	if _, ok := m.resolve("anyone@nosuchdomain.com"); ok {
		t.Fatal("unknown domain should not resolve")
	}
	if !m.rejectUnmatched("x@example.com") {
		t.Fatal("expected rejectUnmatched true")
	}
}

// A refusing domain's access map accepts postmaster (RFC 5321 §4.5.1, and the
// DMARC rua points at it), so with no alias and no catch-all SMTP delivery
// must carry it to the site, never refuse it after acceptance (a bounce). It
// seals to the tenant's transport key, which the site always holds. resolve()
// itself still answers no such recipient (Direct, seal target). An alias for
// postmaster, or a catch-all, still decides as before.
func TestResolvePostmasterOnARefusingDomain(t *testing.T) {
	m := &routingMap{
		Version:    1,
		Recipients: map[string]routingEntry{},
		Tenants:    map[string]tenantConfig{"main": {TransportPublicKey: "tpk"}},
		Domains: map[string]domainEntry{
			"refuse.example": {CatchAllMode: "none", RejectUnmatched: true, PublicKey: "dpk", KeyKind: "client", Tenant: "main"},
			"all.example":    {CatchAllMode: modeStore, RejectUnmatched: true, PublicKey: "cpk", Tenant: "main"},
		},
	}
	if _, ok := m.resolve("postmaster@refuse.example"); ok {
		t.Fatal("resolve() must still answer no such recipient: Direct and the seal target read it")
	}
	entry, ok := m.postmasterFallback("PostMaster@refuse.example")
	if !ok || entry.Mode != modeStore || entry.KeyKind != keyKindTransport || entry.PublicKey != "tpk" || entry.Tenant != "main" {
		t.Fatalf("postmaster delivery should store under the transport key, got %+v ok=%v", entry, ok)
	}
	if _, ok := m.postmasterFallback("nobody@refuse.example"); ok {
		t.Fatal("the fallback is for postmaster only")
	}
	if _, ok := m.postmasterFallback("postmaster@nosuch.example"); ok {
		t.Fatal("the fallback is for our domains only")
	}
	if entry, ok := m.resolve("postmaster@all.example"); !ok || entry.PublicKey != "cpk" {
		t.Fatalf("a catch-all still takes postmaster, got %+v ok=%v", entry, ok)
	}
	m.Recipients["postmaster@refuse.example"] = routingEntry{Mode: modeStore, PublicKey: "alias-pk", KeyKind: "user", Tenant: "main"}
	if entry, ok := m.resolve("postmaster@refuse.example"); !ok || entry.PublicKey != "alias-pk" {
		t.Fatalf("a postmaster alias still wins, got %+v ok=%v", entry, ok)
	}
}

// TestResolveSRSBounce guards Fix 6: an SRS bounce returning to a forwarding
// domain must resolve to a transport-sealed store even when it matches no alias
// and its domain is a reject_unmatched forwarding subdomain. The map here is a
// LEGACY (pre-tenancy) shape — normalize() must lift it into a synthesized
// tenant so the bounce still seals to the right transport key.
func TestResolveSRSBounce(t *testing.T) {
	m := &routingMap{
		TransportPublicKey: "tpk",
		ForwardingDomains:  []string{"fwd.example.com"},
		Recipients:         map[string]routingEntry{},
		Domains: map[string]domainEntry{
			"fwd.example.com": {CatchAllMode: modeStore, RejectUnmatched: true},
		},
	}
	m.normalize()
	entry, ok := m.resolve("SRS0=abc=de=gmail.com=alice@fwd.example.com")
	if !ok {
		t.Fatal("SRS bounce should resolve")
	}
	if entry.Mode != modeStore || entry.KeyKind != keyKindTransport || entry.PublicKey != "tpk" {
		t.Fatalf("SRS bounce should be transport-sealed store, got %+v", entry)
	}
	if entry.Tenant != legacyTenantSlug {
		t.Fatalf("legacy map SRS bounce should land in the synthesized tenant, got %q", entry.Tenant)
	}
	if tc, ok := m.tenantFor(entry); !ok || tc.TransportPublicKey != "tpk" {
		t.Fatalf("tenantFor should resolve the synthesized tenant, got %+v ok=%v", tc, ok)
	}
	// A non-SRS unknown recipient at a forwarding domain still follows normal rules.
	if _, ok := m.resolve("nobody@notforwarding.test"); ok {
		t.Fatal("unknown non-SRS recipient at unknown domain must not resolve")
	}
	if !isSRSLocalPart("srs0=x@d.com") {
		t.Fatal("isSRSLocalPart should be case-insensitive")
	}
}

// TestSealAndSpoolPreservesRecipientCaseAndSealKey guards R2-3/R2-7: the .meta
// sidecar must carry the recipient's original local-part case (SRS bounce
// hashes are case-sensitive — lowercasing breaks validation on the main box)
// and the exact public key the blob was sealed to (the pull consumer's owner
// fallback when alias grants changed between seal and pull).
func TestSealAndSpoolPreservesRecipientCaseAndSealKey(t *testing.T) {
	pubB64 := testXWingKey

	recipient := "SRS0=AbC9+z=5x=Gmail.com=Alice.Smith@fwd.example.com"
	entry := routingEntry{PublicKey: pubB64, KeyKind: keyKindTransport, Mode: modeStore}
	m := &routingMap{Version: 7}
	spoolDir := t.TempDir()

	raw := []byte("From: mailer-daemon@dest.test\r\nSubject: failure\r\n\r\nbounce\r\n")
	if code := sealAndSpool(raw, recipient, "<>", entry, m, spoolDir); code != exitOK {
		t.Fatalf("sealAndSpool exit %d", code)
	}

	metas, err := filepath.Glob(filepath.Join(spoolDir, "*.meta"))
	if err != nil || len(metas) != 1 {
		t.Fatalf("expected one .meta, got %v (%v)", metas, err)
	}
	data, err := os.ReadFile(metas[0])
	if err != nil {
		t.Fatalf("read meta: %v", err)
	}
	var meta spoolMeta
	if err := json.Unmarshal(data, &meta); err != nil {
		t.Fatalf("parse meta: %v", err)
	}
	if meta.Recipient != recipient {
		t.Fatalf("recipient case not preserved: %q", meta.Recipient)
	}
	if meta.PublicKey != pubB64 {
		t.Fatalf("seal public key missing from meta: %q", meta.PublicKey)
	}
}
