package doh

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
	"unicode/utf8"

	"scrolldaddy-dns/internal/resolver"
	"scrolldaddy-dns/internal/ruleset"
	"scrolldaddy-dns/internal/source"
)

type fixedSources source.Health

func (f fixedSources) Health() source.Health { return source.Health(f) }

func healthOf(t *testing.T, passthrough bool, sh source.Health) (int, map[string]interface{}) {
	return healthWith(t, passthrough, sh, "/nonexistent")
}

func healthWith(t *testing.T, passthrough bool, sh source.Health, record string) (int, map[string]interface{}) {
	c := ruleset.New()
	res := resolver.New(c, nil, nil, "127.0.0.1:1", "127.0.0.1:1")
	res.SetPassthrough(passthrough)
	h := New(res, c, nil, nil, fixedSources(sh), make(chan struct{}, 1), "", "", "9.8.7")
	h.updateRecord = record
	rec := httptest.NewRecorder()
	h.health(rec, httptest.NewRequest(http.MethodGet, "/health", nil))
	var body map[string]interface{}
	if err := json.Unmarshal(rec.Body.Bytes(), &body); err != nil {
		t.Fatal(err)
	}
	return rec.Code, body
}

func TestHealth(t *testing.T) {
	good := source.Health{SourceOK: true, Sources: []source.SiteHealth{{Host: "site.example", OK: true}}, BlocklistsMissing: []string{}}
	late := source.Health{SourceOK: false, Sources: []source.SiteHealth{{Host: "site.example", OK: false}}, BlocklistsMissing: []string{}}
	gap := source.Health{SourceOK: true, Sources: good.Sources, BlocklistsMissing: []string{"https://lists.example/dead"}}
	old := source.Health{SourceOK: true, Sources: good.Sources, BlocklistsStale: 2, StaleCategories: []string{"ads", "malware"}}

	cases := []struct {
		name        string
		passthrough bool
		sh          source.Health
		code        int
		status      string
	}{
		{"every site answering, every list loaded", false, good, 200, "ok"},
		{"a site not answering, filtering from the cached copy", false, late, 200, "stale"},
		{"a list that has never loaded", false, gap, 200, "stale"},
		{"a list not downloaded for days", false, old, 200, "stale"},
		{"passthrough: nothing to filter with", true, late, 503, "degraded"},
	}
	for _, c := range cases {
		code, body := healthOf(t, c.passthrough, c.sh)
		if code != c.code || body["status"] != c.status {
			t.Errorf("%s: %d %v, want %d %s", c.name, code, body["status"], c.code, c.status)
		}
		if _, ok := body["db_connected"]; ok {
			t.Errorf("%s: db_connected is gone", c.name)
		}
		for _, k := range []string{"source_ok", "sources", "blocklists_missing", "last_reload", "uptime_seconds", "version", "blocklists_stale"} {
			if _, ok := body[k]; !ok {
				t.Errorf("%s: /health carries %s", c.name, k)
			}
		}
	}
}

func TestHealthNamesWhatIsOldAndSinceWhen(t *testing.T) {
	_, body := healthOf(t, false, source.Health{SourceOK: true, BlocklistsMissing: []string{}})
	for _, k := range []string{"source_down_since", "blocklists_stale_names", "update_state", "update_package"} {
		if _, ok := body[k]; ok {
			t.Errorf("with nothing to say, %s is absent", k)
		}
	}
	if body["version"] != "9.8.7" {
		t.Errorf("the version: %v", body["version"])
	}

	since := time.Date(2026, 12, 30, 8, 0, 0, 0, time.UTC)
	_, body = healthOf(t, false, source.Health{SourceDownSince: since, BlocklistsStale: 1,
		StaleCategories: []string{strings.Repeat("é", 200), "last"}})
	if body["source_down_since"] != "2026-12-30T08:00:00Z" {
		t.Errorf("since when: %v", body["source_down_since"])
	}
	names, _ := body["blocklists_stale_names"].(string)
	if len(names) == 0 || len(names) > 300 || !utf8.ValidString(names) || strings.ContainsRune(names, utf8.RuneError) {
		t.Errorf("the names fit in 300 bytes and end on a whole character: %d bytes", len(names))
	}
}

func TestHealthCarriesTheUpdatersRecord(t *testing.T) {
	record := filepath.Join(t.TempDir(), "update.json")
	good := source.Health{SourceOK: true}
	os.WriteFile(record, []byte(`{"state":"waiting","since":"2026-12-31T06:00:00Z","checked":"2026-12-31T06:15:00Z",
		"package":"0.9.20","taken":"2026-12-30T06:01:00Z","tried":"0.9.21","caddy":"2.11.9","reason":"peer_first","secret":"no","extra":{"a":1}}`), 0o644)
	_, body := healthWith(t, false, good, record)
	for k, want := range map[string]string{"update_state": "waiting", "update_since": "2026-12-31T06:00:00Z",
		"update_checked": "2026-12-31T06:15:00Z", "update_package": "0.9.20", "update_taken": "2026-12-30T06:01:00Z", "update_tried": "0.9.21", "caddy_version": "2.11.9", "update_reason": "peer_first"} {
		if body[k] != want {
			t.Errorf("%s = %v, want %s", k, body[k], want)
		}
	}
	if _, ok := body["secret"]; ok || body["extra"] != nil {
		t.Error("only the known fields are passed on")
	}
	os.WriteFile(record, []byte(`{"state":["current"],"package":7}`), 0o644)
	_, body = healthWith(t, false, good, record)
	if body["update_state"] != nil || body["update_package"] != nil {
		t.Error("a field that is not text is left out")
	}
	os.WriteFile(record, []byte(`{"state":"curr`), 0o644)
	if code, body := healthWith(t, false, good, record); code != 200 || body["update_state"] != nil {
		t.Error("a record cut short is no record, and health still answers")
	}
}
