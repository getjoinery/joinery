package resolver

import (
	"fmt"
	"sort"
	"strings"

	"github.com/miekg/dns"
	"scrolldaddy-dns/internal/ruleset"
)

// checkNames are ordinary names no list blocks. The first one the upstream
// answers is enough.
var checkNames = []string{"example.com", "iana.org"}

// SelfCheck proves that this program, with the lists in c, does its two jobs:
// one name from every loaded list is blocked through the category it belongs
// to, and an ordinary name is answered by the upstream. It asks as made-up
// devices, one for each category, in a cache of its own, so no member's
// device is touched. The error names everything that failed.
func SelfCheck(c *ruleset.Cache, primary, secondary string) error {
	categories := c.Categories()
	keys := make([]string, 0, len(categories))
	devices := map[string]*ruleset.DeviceInfo{}
	for cat := range categories {
		keys = append(keys, cat)
		devices["check-"+cat] = &ruleset.DeviceInfo{
			ResolverUID:     "check-" + cat,
			IsActive:        true,
			ScheduledBlocks: []ruleset.ScheduledBlock{{Name: "check", IsAlwaysOn: true, BlockKeys: []string{cat}}},
		}
	}
	sort.Strings(keys)
	r := New(c.WithDevices(devices), nil, nil, primary, secondary)

	var failed []string
	lists := 0
	for _, cat := range keys {
		for _, url := range categories[cat] {
			name := c.AnyDomain(url)
			if name == "" {
				continue // not loaded; the caller decides whether that will do
			}
			lists++
			res := r.Resolve("check-"+cat, question(name))
			if res.Result != ResultBlocked || res.Category != cat {
				failed = append(failed, fmt.Sprintf("%s: %s from %s is %s, not blocked", cat, name, url, res.Result))
			}
		}
	}
	if lists == 0 {
		failed = append(failed, "no list is loaded, so nothing is blocked")
	}
	if len(keys) > 0 {
		if err := checkForward(r, "check-"+keys[0]); err != nil {
			failed = append(failed, err.Error())
		}
	}
	if len(failed) > 0 {
		return fmt.Errorf("%s", strings.Join(failed, "; "))
	}
	return nil
}

func checkForward(r *Resolver, uid string) error {
	var last string
	for _, name := range checkNames {
		res := r.Resolve(uid, question(name))
		if res.Result == ResultForwarded && res.DNSResponse.Rcode == dns.RcodeSuccess && len(res.DNSResponse.Answer) > 0 {
			return nil
		}
		last = fmt.Sprintf("%s is %s with no address", name, res.Result)
	}
	return fmt.Errorf("the upstream answers no ordinary name: %s", last)
}

func question(name string) *dns.Msg {
	q := new(dns.Msg)
	q.SetQuestion(dns.Fqdn(name), dns.TypeA)
	return q
}
