package resolver

import (
	"net"
	"strings"
	"testing"

	"github.com/miekg/dns"
	"scrolldaddy-dns/internal/ruleset"
)

// fakeUpstream answers every A question with one address, or with none.
func fakeUpstream(t *testing.T, answers bool) string {
	pc, err := net.ListenPacket("udp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &dns.Server{PacketConn: pc, Handler: dns.HandlerFunc(func(w dns.ResponseWriter, q *dns.Msg) {
		m := new(dns.Msg)
		m.SetReply(q)
		if answers {
			rr, _ := dns.NewRR(q.Question[0].Name + " 60 IN A 192.0.2.1")
			m.Answer = append(m.Answer, rr)
		}
		w.WriteMsg(m)
	})}
	go srv.ActivateAndServe()
	t.Cleanup(func() { srv.Shutdown() })
	return pc.LocalAddr().String()
}

func TestSelfCheck(t *testing.T) {
	up := fakeUpstream(t, true)
	c := ruleset.New()
	c.LoadForTest(map[string]*ruleset.DeviceInfo{"member": {ResolverUID: "member", IsActive: true}}, map[string]map[string]bool{
		"ads":     {"ads.example": true},
		"malware": {"bad.example": true},
	})
	if err := SelfCheck(c, up, up); err != nil {
		t.Errorf("every list blocks and the upstream answers: %v", err)
	}
	if c.GetDevice("check-ads") != nil || c.GetDevice("member") == nil {
		t.Error("the made-up devices stay out of the real cache")
	}

	// safesearch is a rewrite, not a category: a list under its key blocks nothing.
	c.LoadForTest(nil, map[string]map[string]bool{"ads": {"ads.example": true}, FilterKeySafeSearch: {"dead.example": true}})
	if err := SelfCheck(c, up, up); err == nil || !strings.Contains(err.Error(), "dead.example") {
		t.Errorf("a list that blocks nothing is named: %v", err)
	}

	c.LoadForTest(nil, map[string]map[string]bool{"ads": {}})
	if err := SelfCheck(c, up, up); err == nil || !strings.Contains(err.Error(), "no list is loaded") {
		t.Errorf("no list loaded fails: %v", err)
	}

	c.LoadForTest(nil, map[string]map[string]bool{"ads": {"ads.example": true}})
	silent := fakeUpstream(t, false)
	if err := SelfCheck(c, silent, silent); err == nil || !strings.Contains(err.Error(), "upstream") {
		t.Errorf("an upstream with no address for any ordinary name fails: %v", err)
	}
}
