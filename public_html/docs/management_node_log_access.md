# Management Node Log Access

Log access is an extra permission, beyond what a site's agent normally does for
its management node. Without it, a connected management node runs upgrades,
backups and health checks (counts and states, such as disk use, failed services
and how many errors were logged), but cannot read the site's logs or its
server's configuration files. A health check does report how the server itself
is set up for sign-in: the fingerprints and labels of the SSH keys allowed to
sign in as root, and which users SSH accepts. Those belong to whoever runs the
server, not to the site's members. It reports the server's own public addresses
too (IPv4 and IPv6), so the management node can reach it directly: never a
private address, and never one on a tunnel, VPN or bridge. It says whether the
server's kernel refuses the modules on Joinery's own never-load list: the names
on that list that are loaded anyway or not refused, and the driver a listed
module is left loadable for. No other module is named there. The management
node may also ask about one kernel module by name: whether the kernel has it
loaded, has it built in or could load it, how many things hold it, the names
of up to 16 loaded modules built on it, and whether the never-load list
refuses it. That is never a list of everything loaded, and never a module's
size, settings or memory address; inside a site container it reads nothing,
because the kernel there is the host's. The management node may ask what is
keeping the server busy: how the processor's time was spent over three
seconds, the ten programs using the most processor and the ten holding the
most memory, the five busiest system services, and the programs the kernel
stopped for want of memory in the last seven days. A program is named by its
short name (`php-fpm8.5`, `postgres`), the system service it runs under, and
the system account it runs as. That is never a program's command line or
arguments, a file it has open or a process number, and an account a person
signs in with is given as a number, never by name. It also reports a fixed list of the
site's own on/off and choice settings (whether debug mode is on, whether HTTPS
is forced, which server the site takes releases from, its time zone and theme)
and how the site sends mail; never a setting that holds a key, an address or
free text. A health check may ask the site's own payment, mail and hosting
providers whether its saved keys open and its webhook is set up, read-only. It
reports pass, warning or failure with a reason word, never an account id, key,
domain or message. A health check may also ask the site whether its own code is
signed. It reports one word from a fixed list for Joinery itself and for each
plugin and theme the site knows as a package, by the package's name (such as
signed, not signed, changed since signing, or signed by a key the site does not
trust, and then whether that key is one the site retired). A folder the site
does not know as a package is counted, never named, and no key or file name is
reported. With it, the management node may also read the
logs and files listed below. The site's owner turns this on or off on
the site's **Management Node** page (`/admin/admin_management_node`), under
**Extra permissions: logs and host configuration**. It is off until the owner
turns it on, and does nothing while the site is not connected.

It exists so that whoever runs the management node can see why something went
wrong (a failed upgrade, a stuck service, a mail problem) without signing in to
the server.

## How it is enforced

The site's agent decides, on the site's own server. While the switch is off,
the agent refuses every request for a log or a configuration file and tells the
management node why, whatever the management node asks. It reads only the
files and tables named on this page; there is no request that names a path or
runs a query of the management node's choosing.

Before anything leaves the server, the agent masks passwords, tokens, network
addresses and the personal half of email addresses in what it sends. Where a
database error would repeat a row or the values of a query, the agent keeps
the kind of error and drops the values.

That holds for the result of every job, not only for logs. When the management
node runs an update, a backup, a restore or an installer on the site, the
job's own output (each step it took, and why it stopped if it did) is sent
back with the result, with or without this permission, masked the same way. A
job keeps a value unmasked only where that value is its answer and is not
about a person: a key's fingerprint, the address a service listens on, a
public DNS record.

One job sends file names. Restoring a site's offloaded files tells the
management node which stored files it still needs, by the names they are
stored under, so that the management node can fetch them from backup storage.
A stored name begins with the name its owner gave the file.

## What it may read

### Site logs

The last 200 lines, and the previous day's copy:

- Error log: `logs/error.log`
- Scheduled tasks log: `logs/cron_scheduled_tasks.log`
- AI worker log: `logs/joinery_ai_worker.log`
- Install executor log: `logs/install_executor.log`
- Host converger log: `/var/log/joinery/host_converger.<site>.log` (in a site
  container `/var/lib/joinery/sites/<site>/host_converger.log`; the journal on a
  host with a data root)
- Pull log, on a server that follows git main: `logs/follow_main.log`
- The scripts root started that are not its own tools and so ran as the web
  user, one line each:
  `/var/lib/joinery/sites/<site>/unlisted_root_scripts.log`
- PostgreSQL cluster log
- The agent's own log, where it runs in a site container:
  `/var/log/joinery-agent.log`. It holds the agent's starts and stops, joins,
  updates of itself and restarts, and each job's number, name and outcome. For
  a job that failed or was refused it holds the error text, which can quote
  something the job was asked or a line of a command's error output; never
  everything a job was asked, and never its answer. The file is not cleared
  when a server moves to another management node, so it can hold lines from
  under the previous one. On a host this is in the journal
- The web server's access log, rebuilt as time, method, path, status, size and
  duration only: no visitor address, referrer, browser or query string, and any
  part of a path that looks like a token is cut

The error log and the scheduled tasks log can also be counted: how many times
each of a fixed list of problem markers (a fatal error, a permission refusal,
mail sent unsigned and so on) appears since a given time.

### Database logs

Any rows of the last week, 200 at a time, selected columns only:

- Logins: who and when, not the address
- Requests: feature, action, result and timing, not the address
- Events
- Form errors: the error and the page, not what was typed
- Webhooks: provider, event and result, not the payload
- Errors: the site's error table, with the message cut to 500 characters, never
  the stack trace
- Outbox: when the site sent mail, which kind (its template, such as password
  reset or a payment reminder) and to which domain. Never an address, a subject
  or a body, and never the mail members write or forward themselves.
- Mailbox, where the Mailbox plugin runs: how many messages each of the site's
  mail domains received in each hour and what became of them (stored,
  forwarded, rejected, filed as a report), as counts only; and the delivery
  reports from mail providers it filed (when, which provider, whether it could
  be read). Never who wrote, what about, or any address.
- Updates: each update the site ran, what it ended as and why

### System service logs

Any part of the last week, 200 lines at a time, of:

- Apache, PostgreSQL, cron, fail2ban and the Joinery agent
- Unattended upgrades, apt-daily, apt-daily-upgrade, logrotate, fstrim,
  e2scrub_all and man-db
- The mail apps gateway, where it runs
- The host converger, which runs the server's installers

The management node asks for the newest lines, or for a stretch of up to an
hour ending any time in the last week. Asked often enough, that is the whole
week of a service's log. It can also ask how many times one of three fixed
things happened in a service's log over up to a week (a script the platform
refused to run as root, an installer that failed, a program that ended with
exit status 70); the answer to that is a number, with no lines.

The mail server's log, where the site receives mail with its own mail server,
is never sent as lines. It is summarised over up to the last week: how many
connections came, how many messages were delivered, deferred or refused and
why, and for the newest 20 the time, the sender's domain and which of the
site's mail domains it was for. For a sender a blocklist refused, the domain of
the sending server too. Never an address, an IP address, or anything a message
says.

It also counts the mail the server itself handed to its mail server. For mail a
system account sent (a scheduled job, a system notice), the newest 10 with the
time, what became of each, and whether it was to or from one of a fixed list of
system names (root, postmaster and the like) at the site's own domain. Mail the
site and its members send through the server's own mail server, and mail a
person's account on the server sent, is numbers only: how many, and as totals
how many were delivered on the site, sent on, refused or still waiting. Never
who sent it or to whom.

It says how many times the mail server reported a problem of each kind (a
service it could not reach, a table it could not read, a setting it does not
know, no space, a certificate problem), with the name of the server's own
setting, table or service when that is what failed. And it says how many
messages are waiting to be sent, how long the oldest has waited (under an hour,
under four hours, under a day, or longer) and why, as totals. Still never as
lines, never an address, and never a list of the messages waiting.

### Host configuration files

The first 400 lines of:

- fail2ban: `/etc/fail2ban/jail.local`, `jail.d/joinery-sshd.local`,
  `jail.d/joinery-apache.local`
- Apache: `/etc/apache2/apache2.conf`, `mods-available/mpm_event.conf`,
  `conf-available/joinery-remoteip.conf`, `conf-available/joinery-http2.conf`,
  `conf-available/joinery-uploads.conf`,
  the site's `sites-available` files
- PHP-FPM: `/etc/php/*/fpm/php.ini`
- Logging: `/etc/systemd/journald.conf.d/size-limit.conf`, the site's
  `/etc/logrotate.d` file
- Scheduled tasks: the site's, the agent's and certbot's files in `/etc/cron.d/`
- Updates: `/etc/apt/apt.conf.d/20auto-upgrades`, `50unattended-upgrades`
- Docker: `/etc/docker/daemon.json`
- Hardening: `/etc/sysctl.d/99-security.conf`
- Mail: `/etc/postfix/main.cf`, `master.cf`, and the rspamd files in
  `/etc/rspamd/local.d/` and `override.d/options.inc`

## Never read or sent

- Member addresses, submitted form contents and webhook payloads
- Members' mail, files and other content
- Files holding keys or passwords, such as the mail signing keys, the
  certificates and `Globalvars_site.php`
- Who signed in to the server over SSH, or from where
