# DNS servers

A DNS server answers members' encrypted DNS queries and blocks what each member's
rules say. It is a machine of its own, not a Joinery site: it reads the rules from
one or more sites and downloads the blocklists itself. Two servers behind one name
cover for each other.

It runs two programs, both shipped in this plugin's package:

| Program | On the server | What it does |
|---|---|---|
| The DNS program, `scrolldaddy-dns` (`provisioning/dns-server/`, Go) | `/usr/local/bin/scrolldaddy-dns`, `scrolldaddy-dns.service`, user `scrolldaddy` | Reads the sites, holds the blocklists, answers queries on `localhost:8053` |
| Caddy with the Cloudflare DNS module (`provisioning/caddy/`) | `/usr/bin/caddy`, `caddy.service` | Holds the certificate and passes HTTPS on to the DNS program |

The Joinery agent runs beside them, joined to no management node. It takes no jobs
and opens no port; it checks signatures, installs the support bundle, and so keeps
the server's security fixes current (Server Manager overview, *A machine whose agent
never joined keeps itself current*).

## How a server filters

- Every `SCD_RELOAD_INTERVAL` seconds (60) it asks each site for its snapshot
  (`dns_filtering/resolver_snapshot`), naming the version it holds. An unchanged site
  answers in a few bytes.
- The snapshot names the blocklists by category, with mirrors for some. The server
  downloads each address when it is missing or older than
  `SCD_BLOCKLIST_REFRESH_HOURS` (24), and tries the mirrors in order when the address
  itself fails.
- **A list is never dropped for want of a new one.** A download that fails, or holds
  fewer than 10 names, leaves the last copy in force. When a site gives a category new
  addresses, the old lists stay in force until every new address has loaded once.
- The last good snapshot of each site and copy of each list are on disk in
  `/var/lib/scrolldaddy/cache/`, so a server that starts while its sites are down
  filters from its first query.
- With nothing on disk and no site answering, `fail_mode` in `dns.json` decides:
  `open` answers unfiltered until the first snapshot, `closed` answers nothing.

A query is decided in this order, and the first match wins: unknown device (refused),
custom allow rule, SafeSearch and SafeYouTube, custom block rule, service block,
category blocklist, the upstream resolver.

## How a server stays current

Nobody logs in to update one. `joinery-dns-update.timer` runs
`provisioning/dns_server_update.sh` from the support bundle every 15 minutes, and
`provisioning/install_dns_server.sh --machine`, run by the host converger, keeps that
timer in place on every machine that has `/etc/scrolldaddy/scrolldaddy.env`.

In the four hours before the server's reboot hour, less the last half hour, a look:

1. Asks the upgrade server which `dns_filtering` package is released, at most once an
   hour. The package this server took last is the end of it.
2. Fetches a newer package and has the agent check it: our release key, the public
   log, every file. An older package is refused, and so is one that unpacks to more
   than 400 MB, before it is unpacked.
3. Compares the package's two programs and the service file with the ones here. When
   none differs, the package is taken and nothing is restarted.
4. Waits its turn when there is another server (`SCD_PEER_URL`). The server with the
   higher public IPv4 address goes first; the other follows once the first has run the
   package for an hour. While the other does not answer, or answers unfiltered, or had
   to put the package back, this one is not touched. Just before a swap each server
   says in `/health` that it is `swapping` and then looks at the other: one that sees
   the other doing the same waits for its next look.
5. Runs the new DNS program with `--prime` beside the running one, as the service's
   user: it fills the cache and checks that it blocks a name of every category and
   answers ordinary names. When memory is short the kernel ends this one first.
6. Swaps the program by rename and restarts. It must answer `/health` as the new
   version within 30 seconds and go on for 20 more. The moment it has died, or at the
   end of that, the old one goes back.
7. Tries the new Caddy the same way: it must have the Cloudflare module and accept the
   server's Caddyfile, and after the swap `/health` must answer through it under the
   public name. Otherwise the old one goes back.

A swap cut short, by a power loss say, is settled at the next look, within two or three
minutes of the server starting: the program in place serves, or the old one goes back.

When the old program cannot be put back (a full disk) or does not serve once it is, every
look tries it again, at any hour, until it serves. A newer package may still go in
meanwhile. Held updates, or a DNS service that is switched off, stop that too: somebody is
at work on the server. Until it serves `update_reason` is `dns_down` or `caddy_down`.

A program that was put back is remembered by its hash and tried once more, on a later
night (12 hours or more after), once the old one serves: the server may have been too busy
to answer. Until then `update_reason` is `dns_once` or `caddy_once`, and the other server
waits. Put back a second time it is not tried again, whichever package carries it, and
`update_reason` is `dns` or `caddy`; the next package with another program is tried.

The settings, the Caddyfile, the Cloudflare token, the certificates and the logs are
never written by an update.

| To | On the server, as root |
|---|---|
| Stop updates | `touch /etc/scrolldaddy/hold_updates`; delete the file to go on |
| Look at once | `bash /opt/joinery-agent/tree/public_html/plugins/dns_filtering/provisioning/dns_server_update.sh now` (turn, checks and hold still count) |
| See what it did | `journalctl -u joinery-dns-update` |
| Try a program again at once, or one that was put back twice | delete `/var/lib/scrolldaddy-update/put_back`, then look at once |

`/var/lib/scrolldaddy-update/update.json` records the last look. `/health` passes it
on, which is how the other server knows whose turn it is and how the management node
hears of trouble (`plane:dns_server`, Server Manager overview).

### Changing a program

Change the source under `provisioning/`, raise `version` in `dns-server/main.go` (or
the versions in `caddy/go.mod`, then `go mod tidy`), and release. A publish builds both
programs into `dns-server-bin/` and `caddy-bin/`, for x86_64 (`DnsServerPublisher`,
`DnsCaddyPublisher`), and the servers take them on their next night. The version must
rise with every change of the program: step 6 checks for it.

`dns_server_go_gate.sh` runs the program's own tests, `dns_server_update_gate.sh` every
way an update can go.

No folder of the source may be named `cache`, `logs` or `uploads`: the platform leaves
those out of what it signs.

## Setting up a server

A new Ubuntu 26.04 server, x86_64, 1 GB of memory. Before starting:

- Give the public name an A record for this server, and the server a name of its own
  (`dns1.example.com`). Their zone is on Cloudflare, DNS only, not proxied.
- Make a Cloudflare API token with **Zone / DNS / Edit** on that zone. Certificates come
  by a DNS challenge, since the public name reaches either server.
- On each site this server filters for, set its addresses in the DNS Filtering settings
  and issue it a key under **DNS server access**. Keep the line shown.

Then, as root on the server:

```bash
cd /root && apt-get update
curl -fsSL -o joinery.tar.gz https://getjoinery.com/utils/latest_release
mkdir joinery && tar -C joinery -xzf joinery.tar.gz
bash joinery/maintenance_scripts/install_tools/install_agent.sh --siteless --dist-dir=/root/joinery/public_html/agent_dist
joinery-agent bundle install joinery/public_html/agent_dist/support_bundle.tar.gz --statement=joinery/public_html/agent_dist/RELEASE_STATEMENT
bash /opt/joinery-agent/tree/public_html/plugins/dns_filtering/provisioning/install_dns_server.sh setup --reboot-time=09:00
```

The last command asks for the site line, the other server's address, the two names, who
may call this server's own name, and the Cloudflare token. It writes the settings,
puts in both programs from the released package, fills the cache, and starts. What is in
place already is kept, so a setup that stopped can be run again.

`--reboot-time` is the hour (UTC) the server reboots itself when an update of Ubuntu
needs it. Give two servers different hours.

For a second server, set `SCD_PEER_URL` on the first too, add the second's address to
`remote_ip` in the first's Caddyfile, and restart both services there.

## Files on the server

| File | What |
|---|---|
| `/etc/scrolldaddy/scrolldaddy.env` | Settings: `root:scrolldaddy`, not readable by others. `scrolldaddy.env.example` beside it explains each |
| `/etc/scrolldaddy/dns.json` | DNS answer cache, query log, `fail_mode` |
| `/etc/scrolldaddy/reboot_time` | The reboot hour, which also places the update hours |
| `/etc/caddy/Caddyfile` | The public name (`/resolve/*` and `/health` only) and the server's own name (the API, for the site and the other server only) |
| `/etc/systemd/system/caddy.service.d/cloudflare.conf` | The Cloudflare token, root only |
| `/var/log/scrolldaddy/queries/` | One query log per device that has logging on. The program's own log is in the journal: `journalctl -u scrolldaddy-dns` |
| `/var/lib/scrolldaddy/cache/` | Snapshots and blocklists |
| `/var/lib/scrolldaddy-update/` | The updater's record and the previous programs |

`/usr/bin/caddy` is diverted (`dpkg-divert`): an update of Ubuntu's caddy package writes
`/usr/bin/caddy.default` and leaves ours in place.

The settings that matter most:

| Setting | |
|---|---|
| `SCD_JOINERY_SITES` | The sites, `https://base\|public_key\|secret` each, separated by commas. Another site is one more entry and a restart |
| `SCD_API_KEY` | What the site sends to read or purge a device's log. The same value stands in the site's DNS Filtering settings |
| `SCD_PEER_URL` | The other server's own name, such as `https://dns2.example.com`; without `https://` this server is not updated. Merges and purges logs across both, and takes turns updating |

A new key issued on the site ends the old one at once: put the new line in the
server's settings and restart it. Until then it filters from its cached copy.

## Endpoints

Through the public name, for everyone:

| | |
|---|---|
| `GET`, `POST /resolve/{uid}` | A DNS-over-HTTPS query (RFC 8484) |
| `GET /health` | See below |

Through the server's own name, for the site and the other server, with `X-API-Key`:

| | |
|---|---|
| `GET /device/{uid}/seen` | When this device last asked, kept in memory only |
| `GET /device/{uid}/log?lines=N` | Its query log, merged with the other server's |
| `POST /device/{uid}/log/purge` | Removes its log on both servers; 502 when the other did not confirm |
| `POST /reload` | Asks the sites for their snapshots now |
| `POST /cache/flush` | Empties the DNS answer cache |
| `GET /test?uid=…&domain=…` | Says what would happen to a query and why, without making one |

On the server itself only, `GET localhost:8053/stats`: devices, lists, names, and how the
answer cache does.

### /health

- **200 `ok`**: every site answers and every blocklist is loaded and fresh.
- **200 `stale`**: it filters, from an older copy. A site does not answer
  (`source_ok` false, `source_down_since`), a list never loaded (`blocklists_missing`),
  or a list has not been downloaded for three days (`blocklists_stale`, and the
  categories in `blocklists_stale_names`).
- **503 `degraded`**: it has nothing to filter with and answers unfiltered. A server that
  was set up or updated as above never starts this way.

It also gives `version`, the updater's last look (`update_state`, `update_since`,
`update_checked`, `update_package`, `update_taken`, `update_tried`, `update_reason`,
`caddy_version`) and the machine's disk and memory.

`update_state` is `current`; `waiting` for the other server; `held`; `not_ready` (the new
program failed a check before the swap); `swapping`; `refused` (the package);
`rolled_back`; or `cannot_look` (the upgrade server did not answer).

## When something is wrong

| Sign | Look at |
|---|---|
| No answer on the public name | `systemctl status scrolldaddy-dns caddy`, then `curl localhost:8053/health`. If that answers, the fault is Caddy's: `journalctl -u caddy -n 50` |
| `source_ok` false | `journalctl -u scrolldaddy-dns \| grep 'snapshot from'`. HTTP 403: the key was replaced or revoked. HTTP 401 *Unauthorized IP*: the server's address differs from the site's settings. *Not the Joinery API's JSON*: something in front of the site answered |
| `blocklists_missing`, `blocklists_stale` | `journalctl -u scrolldaddy-dns \| grep -i blocklist` names the address and the reason. Fix the source in `blocklist_sources.json` and release |
| The certificate does not renew | `journalctl -u caddy \| grep -i acme`. Usually the Cloudflare token: write the new one in `cloudflare.conf`, `systemctl daemon-reload`, restart Caddy |
| A program must go back by hand | `touch /etc/scrolldaddy/hold_updates`, then install `/var/lib/scrolldaddy-update/previous/scrolldaddy-dns` (or `previous/caddy`) over the running one and restart its service |
