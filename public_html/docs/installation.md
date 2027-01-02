# Installation

> **New to Joinery?** The [Quick Start guide](https://getjoinery.com/page/quickstart) walks you through renting a server, configuring your domain, and installing Joinery step by step — no prior experience required.

Deploy Joinery on a fresh Ubuntu 26.04 LTS (or later) server, either in a Docker container or directly on the host (bare-metal). The same `install.sh` script handles both — the deployment mode is auto-detected from whether a port is supplied. Docker mode is how you put several sites on one machine; it is not a sandbox — see [What Docker mode is](#what-docker-mode-is).

## Table of Contents

1. [Quick Start](#quick-start)
2. [Prerequisites](#prerequisites)
3. [Database Access](#database-access)
4. [The Data Root](#the-data-root)
5. [Docker Deployment](#docker-deployment)
6. [Bare-Metal Deployment](#bare-metal-deployment)
7. [Outbound Limits](#outbound-limits)
8. [SSL Certificates](#ssl-certificates)
9. [Cloudflare Proxy Support](#cloudflare-proxy-support)
10. [Themes and Plugins](#themes-and-plugins)
11. [Domain Management](#domain-management)
12. [Site Management](#site-management)
13. [Maintenance Operations](#maintenance-operations)
14. [Troubleshooting](#troubleshooting)
15. [Script Reference](#script-reference)

## Quick Start

### One-liner install (latest version)

Docker:

```bash
mkdir -p /tmp/joinery && \
  curl -sL https://getjoinery.com/utils/latest_release | tar xz -C /tmp/joinery && \
  cd /tmp/joinery/maintenance_scripts/install_tools && \
  sudo ./install.sh docker && \
  sudo ./install.sh site <sitename> <yourdomain.com> <port>
```

Bare-metal:

```bash
mkdir -p /tmp/joinery && \
  curl -sL https://getjoinery.com/utils/latest_release | tar xz -C /tmp/joinery && \
  cd /tmp/joinery/maintenance_scripts/install_tools && \
  sudo ./install.sh server && \
  sudo ./install.sh site <sitename> <yourdomain.com>
```

Replace the parts in angle brackets; `docker`, `server` and `site` stay as they are. `<sitename>` is a short name for the site, used for its directory and its database: 2 to 41 of lowercase letters, digits and `_`, starting with a letter. `<yourdomain.com>` is the site's domain; point its DNS at the server first, so the installer can get its certificate. `<port>` (Docker only) is the host port for the site's web traffic, such as `8080`.

Joinery is intended to have the entire OS to itself and to run sealed: at the end of `install.sh docker` or `install.sh server`, SSH login to the machine is off for every account. The installer says so first and goes on only when you type `Confirm`; to keep SSH login, add `--keep-root-login` to that line. See [SSH login](#ssh-login).

### One-click deployment (Linode StackScript)

A StackScript installs Joinery while the instance first boots, so the deployer fills in a form and never opens a terminal. Select it when creating a Linode, answer the fields, and a few minutes later the site is running with SSL and a login.

The deploy form asks for as little as it can — every field is a chance for someone to abandon the form, and once this is a Marketplace listing each one is expensive to change:

| Field | Required | What it does |
|---|---|---|
| Admin email address | Yes | The admin account's address. Password reset needs a mailbox someone can receive at. |
| Admin password | Yes | The password for that account. Masked in the UI and kept out of the deployment log, which is what the `password` in its field name buys. It is the password the owner keeps; no change is forced at first sign-in. |
| Your domain | Yes | The domain the site is installed as. A site with no domain can get no certificate and every link it emits names an IP address, so the form does not offer that state. `install.sh` run by hand still detects the IP when no domain is given. |
| Linode API token | No | Only useful when the domain's nameservers point at Linode. Needs the Domains Read/Write scope. Creates the zone when the account holds none, then the A record, from the instance, so the first certificate attempt succeeds rather than the retry timer's. Never printed. Once it has proved usable it is sealed into the site for the one DNS publish of the mail records — made during the install when a sending key is supplied, otherwise by the setup wizard's email step — and deleted on use. |
| Email sending API key | No | Sets email up during the install, so the setup wizard's Email step opens on the delivery proof (or a DNS wait) instead of an empty form. The provider is told from the key: every provider one key configures declares the shape of its keys (`SingleKeyProvider`: SMTP2GO, Mailgun, SendGrid, Resend, Brevo, Postmark), and a key no shape matches is tried live against each. `utils/install_mail_provider.php` then runs the wizard's own ceremony: the From address is derived from the admin address on the site's domain, the owner's mailbox is provisioned for it, the domain is registered at the provider where its API allows, its mail records are published through the kept Linode token, and the provider is asked to verify. A key every provider rejects leaves nothing configured and the wizard asks again; the closing summary says which happened. Never printed. |
| Backup bucket, provider, region, key ID, key | No | Fields that together point backups at a bucket during the install. The provider list offers those that need at most a region: Backblaze B2 (preselected), Linode Object Storage, Amazon S3, Wasabi, DigitalOcean Spaces and Hetzner; a provider that needs an endpoint (Cloudflare R2, a generic S3 bucket) is set up in the wizard. Backblaze needs no region. `utils/install_backup_target.php` creates the target, fills the region and endpoint from the catalogue (Backblaze's from its own answer), tests the connection, and makes it the scheduled target — the same as the wizard's "Save and test". A bucket that cannot be reached is removed again and the wizard asks for one. The recovery key that turns nightly backups on is a secret shown once to a human and stays the wizard's. The key is never printed. |

The form declares no SSH key field, and the install places no key and creates no account: root keeps the password the deployer set in Linode, for Linode's web console (Lish). SSH login is off for every account (see [SSH login](#ssh-login)). Region, plan and firewall are the deployer's own Create-form choices; a StackScript cannot preset or hide them, and every field it declares is shown.

**A Linode Cloud Firewall must let the site in.** One chosen on the Create form, or added later, has to allow inbound TCP 80 and 443 (and 25 to receive mail). With 80 closed, Let's Encrypt cannot reach the server, so the certificate never arrives and nobody can open the site; the site's `/https-status` page and `sudo joinery-https-check` show the certificate authority's "timeout during connect" when this is the cause.

**The domain field is the name the site is reached at.** It must point at this Linode. The site's mail server receives at the same name, so an MX record for it names it too (an MX record names a host, never an address). A bare domain that already serves something else (a mail host's web page, a parked page) needs a name of its own, such as `home.example.com`; a site installed under the wrong name is moved with `manage_domain.sh set SITE NEWNAME` (see [Domain Management](#domain-management)).

Neither optional service is a condition of the install. The StackScript only passes these fields on: `_site_init.sh` does the work, so a hand-run `install.sh site` takes the same inputs (see "Services set up at install" below).

Nothing is asked that can be worked out. The site name comes from the domain (or the instance ID); the install is always bare-metal, one site per instance.

There is no credentials file on this path — the owner already knows the password, because they chose it. Every other install writes one, since nobody chose that password.

An instance built this way is entirely the deployer's: no registration, no enrollment, no outbound call beyond fetching the release archive. Its agent runs, as on every install, and connects to nothing until the owner joins a management node.

**How it is put together.** The script hosted at Linode is a short wrapper: it declares the fields, fetches the release archive, checks that it is one we signed, and hands off to `maintenance_scripts/install_tools/linode_stackscript.sh` inside it. All the rest lives in the archive, so it ships with every release and an instance created today installs what was published this morning — with nothing to update on the Linode side. The pasted wrapper is kept in the repo at `maintenance_scripts/install_tools/linode_stackscript_wrapper.sh` so it stays reviewable.

**The release is checked before anything in it runs.** The wrapper carries our public release key (`RELEASE_KEYS`), so the check does not depend on the server the release comes from: whoever controls that server can change the release, not the key. The signature on `RELEASE_MANIFEST` has to be by that key, and the files have to be exactly the ones it lists; otherwise the log says why and nothing is installed. Destroy the instance and tell us; deploying again would fetch the same release. A release older than the wrapper's `OLDEST_RELEASE` is refused too, although it is signed: it could be handed out for something fixed since. The key is pasted at Linode with the rest of the wrapper, so a change of the signing key needs a new paste first ([Deploy and Upgrade](deploy_and_upgrade.md#the-stackscript-names-the-release-keys-too)). An install typed by hand (`curl ... | tar`, above) makes no such check.

If a step fails the script stops and says so in `/var/log/stackscript.log`, rather than continuing into a half-installed box that looks alive. The remedy is to destroy the instance and redeploy with the field corrected.

### Manual transfer

```bash
# Copy the archive to the target server
scp joinery-X-Y.tar.gz root@YOUR_SERVER:~/
ssh root@YOUR_SERVER
tar -xzf joinery-X-Y.tar.gz
cd maintenance_scripts/install_tools

# One-time host setup
sudo ./install.sh docker         # OR: sudo ./install.sh server

# Create your first site (password auto-generated — save it!)
sudo ./install.sh site <sitename> <yourdomain.com> <port>   # Docker (with port)
sudo ./install.sh site <sitename> <yourdomain.com>          # Bare-metal (no port)
```

The presence of a port signals Docker mode; omitting it signals bare-metal. To force either explicitly, use `--docker` or `--bare-metal`. The resolved mode is recorded in the site's `Globalvars_site.php` as `deployment_environment` (`docker` or `baremetal`) — the single source of truth the platform reads instead of probing for a container at runtime.

## Prerequisites

### Server requirements

- Fresh Ubuntu 26.04 LTS or later — `install.sh server` reads the release from `/etc/os-release`, compares it as a version, and refuses anything older. Post-quantum key sealing (X-Wing) reaches ML-KEM through OpenSSL 3.5, which 26.04 is the first LTS to ship, and the installer sets `ffi.enable = On` in the PHP-FPM php.ini so web requests can use it; the host converger keeps it On. On a standalone server the converger then narrows it with a settings file of its own, so that only one class loaded at PHP's start may bind a library (see [Deploy and Upgrade](deploy_and_upgrade.md), "System libraries are bound only at PHP's start"). The installer installs whichever PHP the release offers and derives every package, service, and config path from that, so no version is pinned. To proceed on an older release anyway and finish the setup by hand, pass `--allow-unsupported-os`; post-quantum sealing will not work there. The check is not repeated by `install.sh site`, which presupposes `server` already ran.
- Linux 6.12 or later. Ubuntu 26.04 ships a newer kernel; a container (an LXC guest, a Docker host's site) runs on its host's kernel, and the host's is the one that counts. Every uploaded file is read inside a sandbox that needs it, so `install.sh server`, `docker` and `site` refuse an older kernel. `--allow-old-kernel` proceeds with a warning, and uploaded files may then be saved and not processed
- Root access
- 1 GB RAM. A machine with less is warned and the install goes on: swap (compressed memory) is turned on before anything is installed, and a machine that still runs out stops with `Killed`
- 8 GB disk minimum for a bare-metal server: Ubuntu and what Joinery installs take about 2.3 GiB once the install has slimmed Ubuntu (below), the root disk keeps 3 GiB free, the install leaves itself 1 GiB, and the [data root](#the-data-root) starts at 1 GiB or more. That is enough to try Joinery with one site; a site with real data wants 20 GB. Each further site on the same server puts about 0.5 GiB of code on the root disk, and the office editor plugin 0.7 GiB, so a server with either wants a root disk that much larger. A container host (`install.sh docker`) needs 20 GB: its root disk keeps the larger of 6 GiB and 15% of itself, and its data root holds the site images and starts at 4 GiB or more. A smaller disk works with a spare device for the data root (`--data-root=/dev/sdX`)
- Docker mode: port 8080+ available (or your chosen range)
- Bare-metal mode: ports 80 / 443 available

### What the install removes from Ubuntu

`install.sh server` and `install.sh docker` first remove the parts of Ubuntu's server image a server does not use (`slim_os`), so a small machine has the room for what Joinery installs. A new 26.04 machine goes from 2.6 GiB to 1.2 GiB. `--no-slim` keeps every package.

Only a new machine is slimmed: one with no data root, no site and no container engine. A machine that is already set up is left as it is unless the command is given `--slim`. Each removal is simulated first, and one that would take any package outside the install's own list (`SLIM_MAY_GO`: the packages below and what only they needed) is not made; the install says which package stopped it. So a machine where `awscli` uses Amazon's libraries, or where another kernel's update package depends on the firmware, keeps them.

- **On a virtual machine:** the hardware firmware (Wi-Fi, graphics and phone chips, 0.7 GiB), with Ubuntu's virtual-machine kernel package (`linux-image-virtual`) installed first, since kernel updates otherwise arrive through the package the firmware belongs to; where that package cannot be installed the firmware stays. The kernel headers, unless the machine builds a kernel module (`/var/lib/dkms` holds one). The firmware updater.
- **On any machine:** snap, where `snap list` answers that no snap is installed and none is on disk; the kernel tracing tools; Amazon's libraries and the support-report tool that needs them; the package download cache.
- **Never:** anything on a machine that is not virtual beyond the last list, and nothing inside a container.

### Archive contents

The `joinery-X-Y.tar.gz` archive contains:

- `public_html/` — application code
- `config/` — configuration templates
- `maintenance_scripts/install_tools/` — installer, Dockerfile, defaults
- `maintenance_scripts/sysadmin_tools/` — backup, restore, maintenance utilities

## Database Access

Nothing asks for, generates or keeps a password for PostgreSQL's superuser account (`postgres`), because it has none. Root signs in to it over the local socket by who it is: `pg_hba.conf` names `peer map=joinery_admin` on the `local all postgres` line, and `pg_ident.conf`'s `joinery_admin` map lets the `root` and `postgres` Linux users act as `postgres`. No other account, and no connection over the network or loopback, can sign in as `postgres` at all. On a developer's box the account its tree belongs to (the root-written `config/tree_owner`) is in the map too.

Each site connects as its own role, `joinery_SITENAME`, whose password is generated at install and kept in the site's `Globalvars_site.php` (see [Deploy and Upgrade](deploy_and_upgrade.md), *The site's own database role*).

`install.sh` accepts `--password-file` and `POSTGRES_PASSWORD=` and ignores them.

### Non-interactive deployment

```bash
sudo ./install.sh -y docker
sudo ./install.sh -y -q site <sitename> <yourdomain.com> <port>
```

`-y` accepts all prompts; `-q` suppresses progress output. Both flags work before or after the subcommand — write them first, as above, so every example reads the same way. An unknown flag stops the install with a message.

Without `-y`, a run with no terminal on stdin (cloud-init, CI, piped ssh) still completes: every prompt takes its default. Defaults are conservative — proposals (install Docker, use a suggested port) proceed; destructive choices (overwrite an existing site, delete data volumes, downgrade code) refuse, and only their explicit flags (`--wipe-data`, `--allow-downgrade`) can say otherwise.

## The Data Root

Everything a host keeps as data lives under one mount point, `/srv/joinery`, on a filesystem of its own: a new bare-metal server's database, mail queue, rspamd state and sites' files, and a new Docker host's containers, images and volumes. One place to measure, grow and back up, the same on every install. A site container needs nothing of its own: its volumes are already under Docker's data, on the data root.

`install.sh server` and `install.sh docker` make it on a new host, before anything that keeps data is installed. `--data-root=SIZE` gives its first size and `--data-root=/dev/sdX` a spare device for it; without either it starts at the size below. A root disk that cannot give it its least first size above its reserve (below) stops the install, naming the disk size that would do: the host would have nowhere for its data. The least first size is 1 GiB on a bare-metal server, whose Postgres and mail queue start small (`joinery_data_root.sh create --server`), and 4 GiB on a container host, whose data root holds the site images. A host that already keeps data where the data root would go (a server or Docker host installed before it, or `server` run again on such a box) keeps it where it is and says so; `joinery_data_root.sh migrate` moves it (below).

- **A file, allocated whole.** `/srv/joinery.img` on the root disk, fully allocated so it never promises space the disk lacks, formatted XFS and mounted with project quotas through `/etc/fstab`. The loop device reads the file with direct I/O. `/etc/joinery/data_root` records what backs it; `--data-root=/dev/sdX` (or `joinery_data_root.sh create /dev/sdX`) puts it on a spare device instead, mounted by UUID.
- **Services wait for it.** `joinery-data.target` is reached when `/srv/joinery` is mounted. PostgreSQL, Docker and containerd, Apache, every PHP-FPM version, Postfix and rspamd require it (a drop-in `joinery-data-root.conf` under each unit's `.d/`), so none starts on an empty directory of the root disk. A command that is not a service waits for nothing (the site container engine has no daemon, so every `podman` call is one), so the folder `/srv/joinery` underneath the mount is root's, mode 000 and immutable, as under each bind below: while the data root is not mounted, such a command fails instead of writing to the root disk. `create` locks it before the first mount; on a host made earlier, the first `tick` of each boot locks it while it is empty, names it when it holds files, and records which in `/run/joinery/data-root.mountpoint-seen`: `locked` (immutable), `mode-only` (the root disk's filesystem would not take the immutable flag, which leaves a command run as root free to write there), `holds-files`, `failed` or `unreachable`. The mount carries `nofail`, so a host whose data root fails to mount still boots and its agent can say why.
- **It starts modest and grows as it fills.** XFS grows but never shrinks, so the first size is the one given (`--data-root=SIZE`), or the larger of 16 GiB and a quarter of the root disk when none is, but no more than leaves the root disk its reserve and room besides for the rest of the install (2 GiB; 1 GiB on a bare-metal server). The root disk keeps the larger of 6 GiB and 15% of itself. A bare-metal server's root disk (`create --server`) keeps a fixed 3 GiB instead, whatever its size: it holds the system and the code, which do not grow with the disk or the site. Of the 3 GiB, 2 are for what comes and goes (a failed upgrade's copies of the code, the logs, an update that brings a new kernel) and the last 1 is where the agent's `disk_headroom` recipe fails that disk. The figure is recorded as `root_keeps` in `/etc/joinery/data_root`, and every later growth reads it. A release upgrade of Ubuntu needs several GiB of the root disk for its downloads; on a server at its reserve, bind apt's cache (`/var/cache/apt/archives`) onto the data root for the upgrade. Every minute the host converger runs `joinery_data_root.sh tick`: when the data root has less than the larger of 8 GiB and 20% of its size free, the file grows online to the largest of a quarter more, its used space plus 12 GiB, and its used space over 0.7, as far as the root disk can give. When it cannot grow, the converger's transcript says so once a day, and the agent's `disk_headroom` recipe opens a case when it reaches its floor, as for any full disk. A data root on a device grows only after its provider grows the device, and its filesystem, made and grown, stops 32 MiB short of the device's end, the room an in-place encryption's header takes. On a host with a data root the converger logs to the journal (`journalctl -u joinery-host-converger`): its log file's folder is on the data root, and it must run while the data root is not mounted, since its tick is what repairs one.
- **Nothing runs without it.** While a declared data root is not mounted, the host converger runs no installer, in any mode, and records `data-root-not-ready`; the site's admin header names it with the `status` command, and a `run_plugin_installers` or `host_converge` job goes red with the same reason. A failed growth or unit reload on a mounted data root is reported in the transcript and does not stop the run. A package upgrade that restarts PHP-FPM, Postfix or PostgreSQL while the data root is unmounted cannot start the service, so the package stays half-configured; once the data root is back, `dpkg --configure -a` finishes it. `joinery_data_root.sh status` says what backs it, its size, use and free space, whether it can still grow, each place mounted from it, and what is under it; `check` exits 0 when it is right, 1 with the reason when not, and 2 on a host with none. `units` writes the target's and every service's wait for it again (a service installed after the data root was made, PHP-FPM on a bare-metal server, gets its wait this way; `install.sh server` runs it once PHP is in).
- **The host report shows it.** `host_report`'s `disk_pool` carries the data root's figures, shown on the node page as **Data root**, and the agent's `disk_usage` word reports its biggest directories beside the site tree's.

**The same paths as always.** Packages and the site address their data where they always have; each of those paths is a **bind mount** of its place under the data root, kept by `joinery_data_root.sh bind REL TARGET`, recorded in `/etc/joinery/data_binds`:

| Under `/srv/joinery` | Mounted at | Made by |
|---|---|---|
| `postgresql` | `/var/lib/postgresql` | `install.sh server` |
| `mail/postfix` | `/var/spool/postfix` | `install.sh server` |
| `mail/rspamd` | `/var/lib/rspamd` | `install.sh server` |
| `sites/{site}/{folder}`, for `uploads`, `static_files`, `storage`, `backups`, `logs` and `cache` | `/var/www/html/{site}/{folder}` | `install.sh site` (`_site_init.sh`) |
| `sites/{site}_test/logs` | `/var/www/html/{site}_test/logs` | `install.sh site --with-test-site` |
| `docker` | (Docker's `data-root` in `/etc/docker/daemon.json`) | `install.sh docker` |

A mount, not a symlink: the backup engine, restore, the site census and the permission sweep all treat a symlink as one small file and never go inside it, so a backup would quietly stop carrying the files behind it. To every tool a mounted folder is an ordinary folder. A file moved between two of them (`uploads/` to `static_files/`) is copied rather than renamed; PHP's `rename()` does that by itself.

- Each mount is a unit of its own (`var-lib-postgresql.mount`, `var-www-html-{site}-uploads.mount`) that requires the data root's mount, and `joinery-data.target` requires every recorded one, so a service that waits for the target waits for its folders too.
- The folder underneath each mount is root's, mode 000 and immutable: while the data root is down, nothing writes to the root disk in its place.
- `bind` refuses a path that holds data and changes nothing (exit 3). A new site whose folders already hold data keeps every one of them where it is.
- `check` fails while any recorded mount is not in place, naming it, and the converger's `tick` mounts it again. Because the target requires every recorded mount, a mount whose place under `/srv/joinery` is gone keeps every service that waits for the data root down; take it away with `unbind`.
- `unbind TARGET` takes one away: the target lets it go first, so no service stops, and the path is left an empty folder with its place's owner and mode; the data stays under `/srv/joinery`. `remove-site NAME` takes every mount of a site and its data there; `remove_account.sh` runs it before it removes a bare-metal site's directory.
- **Stopping it by hand.** `joinery_data_root.sh stop`, as root, stops the data root and every service on it (the sockets that would start one first), records what it stopped in `/run/joinery/data-root.stopped`, and leaves it stopped: the tick does not start it again, `status` says `STOPPED`, and the management node shows the machine as stopped by hand, a warning, with no site-down alarm for it or its site containers once the machine's report arrives (it is asked for one as soon as a site stops answering, and the alarm waits for it, ten minutes at most). `joinery_data_root.sh start` mounts it and starts what the stop stopped; a boot starts it too. An encrypted one closes its volume and asks for its key again ([Encrypted data root](encrypted_data_root.md)).
- **A `{site}_test_test` folder.** A companion test site (`{site}_test`) has no test site of its own: its vhost carries no `test.test.` host, and no `{site}_test_test` folders or logs mount are made for it. A host that holds `/var/www/html/{site}_test_test` with a logs mount (`var-www-html-{site}_test_test-logs.mount`) is cleared by hand, as root, once `grep -rl '{site}_test_test' /etc/apache2/sites-enabled/` finds no vhost naming it: `joinery_data_root.sh unbind /var/www/html/{site}_test_test/logs` (it stops and removes the mount unit), then `rmdir /var/www/html/{site}_test_test/logs /var/www/html/{site}_test_test`; its logs stay under `/srv/joinery/sites/{site}_test_test/logs` until removed with `rm -r`.
- Incremental backups ignore the device number (`--no-check-device`): the data root's loop device can come back under another number after a reboot.
- `/var/lib/joinery/host`, the agent and its log, and the code stay on the root disk, so a host whose data root is the thing that failed can still say why. So does each site's `config/`, unless the data root is encrypted: an [encrypted data root](encrypted_data_root.md) takes `config/`, `/var/log` and the rest of what holds the data onto the volume.

**Encrypted.** A new server's disk is encrypted by its cloud provider (Linode's Disk Encryption, asked on at create wherever the region offers it); the data root itself is a plain folder. Joinery's own encryption of the data root is untested and off on every machine. Where it is being tested, the data root can be a LUKS2 volume, made encrypted by `install.sh server|docker --encrypted-data-root --recovery-public-key=KEY`. That is decided at the install: a server in use is never encrypted by us, and its owner who wants it moves the site onto a new one. How it opens at boot, who holds its keys and what else moves onto it: [Encrypted data root](encrypted_data_root.md).

**Moving an existing host onto it.** `joinery_data_root.sh migrate [SIZE|DEVICE]`, as root, moves a host's data onto the data root, making the data root first when the host has none:

- **What moves:** every place in the table above that is on this host and not yet mounted from the data root (PostgreSQL, the Postfix queue, rspamd, each site's six folders, a companion test site's logs), and Docker's data-root, which becomes `/srv/joinery/docker` in `daemon.json`. A directory under `/var/www/html` without `config/Globalvars_site.php` is not a site and is left alone.
- **Before anything changes**, it says every reason it cannot move, and stops: a folder that is a symlink or not on the root disk, a cluster whose `data_directory` is outside `/var/lib/postgresql`, a site that is upgrading, a data root too small for the data with room, or a root disk that cannot hold the data twice. Without a size, a new data root is the largest of the first size above, the data plus 12 GiB, and the data over 0.7, as far as the root disk can give.
- **The move:** it holds every host converger off (their runner locks), stops every running service whose data moves, and cron, waits up to two minutes for anything still holding a file there, copies each place with `rsync` (hard links, ACLs, extended attributes, numeric owners) and compares each copy with its original, nanosecond times included. Only when every copy matches does it switch them: each original is moved aside to `/srv/joinery.old`, each path becomes a mount of its copy, and the services start again. The downtime is the time to copy the data once.
- **A move that does not finish** (a copy that fails or differs, a mount that does not take) puts every folder back, points Docker back, removes what it copied and starts the services again; the host keeps its data where it did.
- **The copies from before** stay at `/srv/joinery.old`, root's only, and `status` says so. `/etc/joinery/data_root_migrated` records the boot that moved them; the first `tick` on a later boot whose `check` passes removes them. Reboot after a move: the reboot is the proof that the data root and every mount come up on their own.
- Run again, it moves only what is not moved yet, so a site added the old way joins the others, and it stops only what keeps the data that moves: a site alone stops the web stack and cron, never PostgreSQL.
- It runs in a systemd unit of its own, `joinery-data-root-migrate.service`, and logs to `/var/log/joinery-data-root-migrate.log`: a caller that goes away (an ssh session, an agent job that times out) does not end it, and a second move is refused while one runs. `systemctl stop` on the unit puts everything back. Run it from `/`, not from inside a folder that moves: the shell that started it counts as holding that folder.
- For the length of the move the stopped units, the host converger, logrotate and unattended upgrades are masked (`systemctl mask --runtime`), so nothing starts them; the move unmasks them before it starts the services, and the log names the command that does it by hand if the move is ever killed outright.

## Docker Deployment

### What Docker mode is

Docker mode is how you run several Joinery sites on one machine. Each site gets a container holding a complete small server — Apache, PHP-FPM, PostgreSQL, cron, and whatever daemons its plugins need — with its own database, its own files and its own host port. The container's job is to keep sites from colliding with each other over ports, database names and file paths.

The container is not a security boundary, and a site is not a sealed appliance that can be dropped safely onto a shared machine. Treat every site on a host, and the host itself, as one trust domain:

- **Each site has a network of its own, but not a wall.** Docker keeps one site's network from another's, so a site cannot connect straight to another site's container. It can still reach the host and whatever the host can reach, including another site's ports where they answer on the machine's own addresses. See [Each site's network](#each-sites-network).
- **The host is part of the site.** HTTPS terminates on the host's Apache, which proxies to the container over plain HTTP on loopback. The certificate, the proxy vhost and the site's DNS all live outside the container.
- **`docker` access is access to every site.** Site data lives in named volumes on the host, `docker exec` opens a root shell in any container, and membership of the `docker` group is equivalent to root on the machine.
- **Root in a container holds six capabilities.** Every site container runs with `--cap-drop=ALL` and only what a site needs back: CHOWN, DAC_OVERRIDE, FOWNER, SETUID, SETGID and KILL. So it cannot open raw sockets, create device nodes or change the container's firewall. There is no read-only root filesystem. On every Docker host `install.sh docker` builds, Docker remaps user ids, so root in a container is an unprivileged user on the host; a host Docker was on before keeps what it had. Processes start as root inside the container; Apache and PHP-FPM drop their workers to `www-data`.
- **No setuid programs.** At every start the container's own filesystem loses its setuid and setgid bits and file capabilities (`_site_supervisor.sh`), each a route from `www-data` to root in the container. Three keep theirs: the [parser jail](document_text.md)'s launcher, which needs root for a moment to switch to the jail user, and Postfix's `postdrop` and `postqueue`, through which `www-data`'s `sendmail` hands mail to the local queue. The site's volumes are not touched.
- **A site's ports answer on the host itself.** A site with a domain publishes its web port on `127.0.0.1`, where the host proxy reaches it, so the proxy — HTTPS, the redirect to it, and the host's fail2ban — is the only way in. A site installed with no domain, or with `--no-ssl`, has no proxy: its web port is its only way in and answers on every interface, and since Docker's forwarding rules are consulted before UFW's, a UFW rule does not close it. The database port publishes on `127.0.0.1` (see [PostgreSQL access](#postgresql-access)), and `install.sh docker` adds a `DOCKER-USER` rule, for IPv4 and IPv6, dropping ports 9080-9099 arriving on the public interface.

`install.sh docker` installs the host's own agent (siteless, joining the management node given with `--management-node=URL --node-name=NAME`); it is the only moment a host agent is installed, and a host built before that step existed gets its agent by running the same command once from a current release tree. With the agent it installs the release's own support bundle (`joinery-agent bundle install`), which installs the host converger, so a host that never joins a management node still runs its host installers and its data root's tick every minute; a host that joins takes newer bundles from its management node. A host that never joins has no source of updates: its agent, its bundle and so its data root's upkeep stay at the release it was installed from until `install.sh docker` is run again from a newer release tree. `install.sh docker` hardens sshd as `install.sh server` does ([SSH login](#ssh-login)), and does the host's housekeeping: fail2ban (see [fail2ban and the real client address](#fail2ban-and-the-real-client-address)), a 100M cap on the system journal, Docker BuildKit garbage collection, swap in compressed memory (zram, the size of memory up to 4G, which never reaches a disk; plain disk swap, a swap file or a partition such as Linode's swap disk, is switched off and zeroed once memory has room, its fstab line kept behind `#joinery-host-swap`, and encrypted swap is kept), apport off, and cleared failed-login logs. The bundle also installs the mail gateway (the mail_apps plugin's `install_mail_gateway.sh --machine`), switched off, with a timer that each minute serves the container sites that have allowed mail apps on ports 993 and 465 (plugins/mail_apps/docs/overview.md, "A site in a container"). It does not configure UFW on a Docker host — the UFW rules in this guide belong to bare-metal server setup.

So run Joinery containers on a machine you control, and put sites that must not reach each other on separate machines rather than in separate containers.

### One-time setup

```bash
sudo ./install.sh docker
```

Checks for Docker, installs Docker CE if missing, starts the daemon, verifies it's operational. On a host Docker is not yet on, it makes the [data root](#the-data-root) first and points Docker's `data-root` at `/srv/joinery/docker` (`install_tools/docker_disk_pool.sh create`), so every container, image and volume lives on it. `--data-root=SIZE|DEVICE` gives its first size or a device. It also turns on Docker's user-id remapping (`userns-remap`) before Docker first starts, so root inside a site container is an unprivileged user on the host (uid 100000 and up) and the files in every site's volumes are owned by those ids, and writes the host's restrictions directory with a file that refuses nothing (`install_tools/host_restrictions.sh init`): a site on a remapping host runs only where that directory is. A host Docker is already on keeps what it has; remapping moves Docker's data under `/srv/joinery/docker/100000.100000` and would leave existing sites behind.

```bash
sudo ./install.sh docker --multi-tenant
```

For a host that will carry sites belonging to different people. It remaps user ids like any new Docker host, and on a host that already has Docker it turns remapping on only when Docker holds no container and no volume, since remapping would leave existing sites behind. A host that already remaps is left as it is. Every site on the host shares the one range, so remapping protects the host from a site, not one site from another. The walls below do that.

Two rules go with a shared host. A site the operator owns, or one that serves a management node, never runs on a host that serves strangers: whatever breaks out of a stranger's site reaches everything on the machine. And twelve sites to a 4 GB host is the blast radius chosen for a shared host, not a figure to tune upward: one kernel flaw reaches every site on the machine at once.

`--multi-tenant` then runs `install_tools/multi_tenant_host.sh install`, which adds two things. They are added on a new host and on one that already remaps, and the agent does not join until they are in place.

- **Walls.** Firewall tables named `joinery_site_walls` (nftables, `inet` for IPv4 and IPv6 alike, plus `bridge`) apply to every site's bridge: `docker0`, and each site's own `jsnetN`. Docker's other networks are not walled.
  - To the host itself, a site reaches only ports 80 and 443. That is enough to load another site's pages through the proxy. Replies pass: the proxy's requests to the site, and the host's reads of the site's database through its published port. The host agent, the host's own database and anything else that listens there are out of reach.
  - Nothing passes from one site to another, across networks or on the same bridge.
  - Nothing from a site reaches port 25 anywhere, or the cloud's metadata address (`169.254.169.254`; over IPv6, `fd00:a9fe:a9fe::1` on Linode and `fd00:ec2::254` on AWS).
  - The host's own outbound port 25 is dropped too.

  `joinery-site-walls.service` loads the walls at every boot, before Docker starts. It runs a root-owned copy of the script at `/usr/local/sbin/joinery-site-walls`. Each load replaces each table whole, in one transaction. Docker itself will not start unless both tables are loaded (a drop-in, `docker.service.d/joinery-site-walls.conf`, runs `joinery-site-walls assert` first). So if the walls fail to load, the sites stay down rather than run without them, and the host report lists `docker.service` as failed. `nftables.service` flushes the whole ruleset when it starts, reloads or stops; a drop-in loads the walls again after each. `multi_tenant_host.sh check` says whether the walls are loaded, whether Docker waits for them, and whether apt will update and reboot, and exits 1 if not. `multi_tenant_host.sh ruleset` prints the rules.
- **Reboot after kernel updates.** Automatic updates run at 05:30 UTC (spread over 30 minutes), after the backup window. When an update needs a reboot, the host reboots at 06:30 on its own clock (UTC unless its owner set it), even with someone logged in. The same holds for a critical fix the hourly check installs by day: its reboot waits for 06:30. A night the host was off is not made up at the next boot, so an update never reboots it in the day or in the middle of its own install. The settings are `/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot` (which also turns on the nightly run) and a drop-in for `apt-daily-upgrade.timer`; host housekeeping keeps both as the release has them. The node page shows how long a reboot has been pending: grey for the first day, amber after.

Running `install.sh docker --multi-tenant` again rewrites only what differs, and reloads the walls only when they changed or are missing, so their drop counts are kept. Host housekeeping does the same on a host that has them (`multi_tenant_host.sh refresh`), so a release that changes the walls reaches the hosts already installed; a ruleset nft refuses leaves the walls and the copy as they were. If the walls cannot be installed (nft refuses the rules, say), nothing is written and the install stops.

It then runs `install_tools/proxy_default_site.sh install`, which gives the host's proxy a **default site**. Apache picks a site by the name a request asks for, and a name no site claims goes to the first site loaded for that port. On a shared host, that would be another customer's site and certificate: for a domain pointed at the host by mistake, a site whose certificate has not been issued yet, or the host's bare address. The default site answers every such request on 80 and 443 with a plain "There is no site at this address" page (404). Over TLS it uses a self-signed certificate for `no-site.invalid`, which names no customer.

- The script installs Apache if it is missing and turns off Ubuntu's `000-default`, which would serve `/var/www/html`.
- It writes `/etc/apache2/sites-available/000-joinery-no-site.conf`, which Apache loads first. Its certificate is at `/etc/ssl/joinery/no-site.invalid`.
- `install.sh site` refuses a Docker site whose name would load ahead of it or take its file name (`0`, `0-x`, `00-a`, `000-a`, `000-joinery-no-site`).
- Host housekeeping runs the install again on every run on a host that has the default site. It rewrites only what differs, turns a returned `000-default` back off, and fails the run if a site loads ahead.
- If Apache refuses the configuration, the script takes it back out and does not reload.
- It fails unless `apache2ctl -S` names the default site as the default on both ports, and the install stops with it.
- `proxy_default_site.sh check` says the same and exits 1 if not.
- The host's Apache runs in a systemd sandbox, `/etc/systemd/system/apache2.service.d/joinery-sandbox.conf`, written by the same install. That Apache runs no PHP: it ends TLS and proxies to the sites. In the sandbox the filesystem is read-only but for Apache's logs, cache and state and every folder its configuration logs to; it has no home folders, a /tmp and devices of its own, no reach to kernel settings, modules or logs, no namespaces, only IPv4, IPv6 and local sockets, systemd's `@system-service` calls, and five capabilities (bind 80 and 443, switch to www-data, hand its socket folder to www-data at a boot, signal its children). `systemd-analyze security apache2` scores it about 2.5.
- When the sandbox is new or changed, Apache is stopped and started in it, as at a boot, and must answer the default site on both ports. If it does not, the sandbox comes back out, Apache starts without it, and the install fails; that sandbox is not tried again for a day (`/var/lib/joinery/apache-sandbox-refused`), so a host where it cannot work is not restarted on every run.
- A host of site containers built without `--multi-tenant` has no default site and the same sandbox: host housekeeping runs `proxy_default_site.sh sandbox` there on every run. It applies where Apache runs no PHP of its own and at least one of its sites proxies to a port on the machine, and does nothing anywhere else. Apache must then answer on the ports it answered on before, or the sandbox comes back out the same way.

**What its sites may run.** Each site's superadmin on a shared host is a customer, so code we did not build never runs there. `install_tools/host_restrictions.sh multi-tenant` writes the host's restrictions to `/etc/joinery/host_restrictions/restrictions` (directory 755, file 644, both root's), one `name=value` per line:

```
unsigned_packages=refuse
```

- Every site container mounts `/etc/joinery/host_restrictions` read-only at the same path. It is the platform's mount, like the six capabilities: it is not a run spec line, and every rebuild adds it. On a host that remaps user ids, no site container is made without the directory.
- A site reads the file through `HostRestrictions`. A file it cannot read as written (a bad line, a value the name does not take, writable by others) counts as every restriction on.
- `unsigned_packages=refuse` means only signed plugins and page themes install. The Plugins and Themes pages show "This host installs only signed plugins and themes" in place of the warning and **Install anyway**, and root's installer refuses an unsigned package with or without an acknowledgement. Unsigned style themes still install: nothing in them runs.
- A copy or restore onto the host is checked before anything is written. It must carry nothing at the site root but the site's own folders, and its code (core, every plugin, every theme) must be exactly what we shipped. See [Backups](backups.md#restoring-onto-a-host-that-runs-only-signed-code).
- No site there is the publishing box, and its code tree is always root's.
- Every converge checks each site's whole code tree and writes the result to the site's `config/code_check`, which is root's: the web user reads it and cannot write it (`fix_permissions.sh`). The host report carries it, and the management node raises an incident when a site's code is not what we shipped (see the Server Manager overview).
- `host_restrictions.sh show` prints the file. Restrictions are set only here, at install.
- Adding a restriction: its name and allowed values go in `HostRestrictions::KNOWN` and the same pair in `HOST_RESTRICTIONS_KNOWN` (`install_tools/_host_restrictions.sh`; `tests/unit/host_restrictions_test.php` fails when the two differ). Then add one `HostRestrictions::has()` check (or `host_restriction_on` in a root shell script) where it applies.

**A suspended site.** Every container site's proxy vhost (`default_proxy_vhost.conf`) carries a switch. While the mark `/etc/joinery/sites/<site>/suspended` exists, the site's name answers on both ports with a plain "This site is suspended" page (503), and nothing reaches the container. The switch is read when Apache loads its configuration. The host agent's `suspended_page` word (`sysadmin_tools/suspended_page.sh show|clear <site>`) places or removes the mark, tests the configuration, reloads Apache, and then asks the proxy what it answers for the site's name.

- A site whose proxy vhost carries no switch is refused.
- If Apache refuses the configuration, the mark goes back as it was.
- certbot's challenge rule loads ahead of the switch, so a suspended site's certificate still renews.
- Removing the site removes its mark.

**A disk allowance per site.** Docker on an ordinary cloud disk cannot cap one container's disk, so one site could fill the disk for all of them. A host that remaps user ids can (every Docker host `install.sh docker` builds): Docker keeps its data on the host's [data root](#the-data-root), which has XFS project quotas, and with user ids remapped a site cannot move its own files out of its allowance. `install_tools/docker_disk_pool.sh can-cap` says whether this host can cap a site's disk, and why not.

`install.sh site SITENAME ... --disk=4G` then gives the site its allowance, and a site install with `--disk` on a host that cannot cap it is refused:

- All of the site's volumes but `backups` and `deploy` share one XFS project, so the allowance covers its whole footprint. `backups` (fleet backups stage there) and `deploy` (an upgrade's staging and the previous code) are each a project of their own, outside the allowance, so a full site can still be backed up and upgraded.
- The project's hard limit is the allowance plus 10%. The site itself stops taking uploads and stored mail at the allowance (`DiskAllowance`), naming what is used and the way out, and inbound mail is deferred so senders retry. The 10% above is left for the database, logs and system writes, so PostgreSQL never meets the wall first.
- The container's writable layer is capped at 1 GB (`--storage-opt size=1G`): packages and temporary files only.
- The allowance is the run spec's `disk=` line, so a rebuild keeps it; `--disk=none` lifts it. The host writes it to the site's `config/disk_allowance`, and the site's status check reports its disk as its use out of the allowance. A hosted site's banner (`HostedPlanNotice`) reads the same figure itself, so its disk row warns at 80% and urges at 95% of the allowance as it stands now. `df` on any of the site's volumes shows the hard limit.
- Site projects are numbered from 1,000,000,000 up to 2,000,000,000 (`/etc/projid`, `/etc/projects`): the site's `joinery_<site>`, and `joinery_<site>.backups` and `joinery_<site>.deploy`, which no other site's name can be. A new number is one past every number in that range already in use on the pool, so a released site's files never join another site's project. Removing the site removes its projects.
- Docker numbers its own layer quotas from the project of the folders it keeps them in, and after every start from past the highest number it finds there, the sites' volumes included. So Docker's data root (`/srv/joinery/docker`) carries project 2,000,000,000 from before Docker's first start, and every folder Docker makes inherits it: Docker's numbers all lie above it, however often Docker restarts. `can-cap` refuses a host whose Docker folders do not carry it.

### A host on the site container engine

`install.sh docker --site-engine` makes a new host whose sites run on the site container engine, Joinery's own build of Podman (`specs/site_container_engine.md`), in Docker's place. Each site gets a block of 65,536 host user ids of its own (`idblock=` in its run spec), so a process that breaks out of one site's container holds no id that owns another site's files. On Docker, every site's ids are the same two host users.

- The engine is built with each release and installed from it (`install_tools/site_engine/`, `install_site_engine.sh converge`); Ubuntu's Podman packages are never installed beside it. Its runtime is Ubuntu's `runc`.
- Host housekeeping converges the engine on every run, so a host takes a new release's engine and filter with no step of its own. The archive is fetched from the management node the host's agent joined, then from the upgrade server (getjoinery.com unless named), and installed only when its hash is the one the release names (`site_engine/ENGINE`).
- Engine hosts run Ubuntu 26.04: the engine is built there and links against its libraries. `install.sh docker --site-engine` refuses any other release before it changes anything.
- Every site runs under Joinery's system call filter, `/etc/containers/joinery-site-seccomp.json`. It is `site_engine/joinery_site_seccomp.json`, which `site_engine/make_site_profile.php` generates from Docker's default (`site_engine/site_seccomp.json`, used only when its hash is the recorded one); Podman's built-in filter lets a process with no admin capability make user namespaces. Beyond Docker's default:
  - A site opens only local, IPv4, IPv6 and netlink-route sockets. Any other answers "not supported" (EAFNOSUPPORT or EPROTONOSUPPORT), which PAM's audit hook in cron, `su` and `runuser` reads as "no audit here" and carries on.
  - ptrace and `process_vm_*`, io_uring, bpf, perf events, the kernel keyring, `unshare`, `setns`, `mount`, `open_by_handle_at`, and module and kexec loading are refused whatever capability a process holds. `strace` and `gdb` do not work inside a site, and PostgreSQL runs its default `io_method=worker`; `io_uring` would be refused.
  - 64-bit programs only: a 32-bit program is killed (SIGSYS) at its first system call.
  - A container runs under the filter it was made with, and carries that filter's hash as its `joinery.seccomp` label. A release that changes the filter reaches every site the night after: the nightly replacement treats a site whose label differs from the host's filter as due (see *When Ubuntu ships a fix*).
  - A refused call is not counted anywhere. The filter refuses it before the kernel's audit hooks run, so audit rules never see it, and the filter does not ask the kernel to log its refusals. The host report's kernel-warning count is the sign of a breakout attempt.
- A site network runs no DNS service of its own: a site asks the host resolver's upstream servers (systemd-resolved's), and the walls stay as they are. The outbound limits let UDP to port 53 of exactly those servers through, at the site's rate on new connections, and drop every other UDP.
- Container storage is on the data root, at `/srv/joinery/containers/storage`. It is the disk pool, as Docker's data root is on a Docker host: the engine's layer folder (`storage/overlay`) carries project 2,000,000,000, so its layer caps are numbered above the sites' allowances, and `--disk` holds.
- A site's database is published on loopback alone: a run spec that publishes port 5432 on any other address runs no site.
- The walls hold `podman-restart.service`, which starts the sites at boot, as they hold `docker.service`.
- A site whose main process dies is back within half a minute: `joinery-site-start.timer` starts every site that has exited and that nobody stopped. The engine's own restart does not work for a site with an id block of its own. The timer runs only while `podman-restart.service` is up, so it starts nothing on a data root that is taken down.
- The admin scripts (holds, restarts, limits, removal, rebase, the host report, the mail gateway) ask the engine through `install_tools/_site_engine.sh`. A script whose tree has no helper answers Docker, except on a machine with the site container engine installed, where it refuses.
- A rebuilt site's untagged images older than ten minutes are removed: the engine builds with no cache.
- It is for a new host; a host with Docker on it refuses `--site-engine`.
- The host agent names the engine by the same rule (`engine.go`), reads a site's volumes under the engine's storage, and copies into a site through it; a site's own agent knows it is in a container by either engine's marker.
- A site moves onto such a host by site copy into a container there. `install.sh site --docker SITENAME - DOMAIN PORT --dormant --copy-of=ID --copy-of-key=KEY --release-tree-only` installs the empty copy quiet from its first process: its own state goes into its container before it starts, and its host holds it off the network from outside (the host's installed `joinery-site-quiet` and the engine's hook, which host housekeeping keeps current; the quiet state in [Deploy and Upgrade](deploy_and_upgrade.md)). It refuses a name the host already has, and a host whose housekeeping has not installed the quiet tool.
- `--release-tree-only` builds a site from the tree install.sh came from and nothing else: no core archive laid over it, no theme, plugin or bundle fetched by the installer. It needs the tree's signed manifest and takes no `--activate`. At first boot the site installs its active theme, which routing needs, through `utils/install_extension.php`, which writes only a package that verifies against the release keys the tree carries. The management node drives it through the host's agent (`site_install`, from the site's verified release); see *Site copy* in the Server Manager docs.
- It is opt-in, for a new host: Docker is the default.

### Create a site

```bash
sudo ./install.sh site SITENAME [DOMAIN_NAME] [PORT] [OPTIONS]
```

| Parameter         | Required | Default   | Notes                                          |
|-------------------|----------|-----------|------------------------------------------------|
| `SITENAME`        | Yes      | —         | Site & database name (e.g., `mysite`)          |
| `DOMAIN_NAME`     | No       | Server IP | Domain for VirtualHost                         |
| `PORT`            | No       | 8080      | Host port for web traffic                      |

The installer:

1. Validates parameters and archive structure.
2. Checks port availability and suggests alternatives on conflict.
3. Prepares an isolated build context.
4. Builds the Docker image.
5. Starts the container with persistent volumes.
6. Verifies the site responds — the probe carries the configured domain in its `Host:` header, so a green check means a visitor can load the site, not merely that Apache is up. A redirect to an HTTPS vhost the install did not create fails the check.
7. Optionally downloads stock themes/plugins (with `--themes`).
8. Displays access info and the list of running containers.

### Multi-site support

Each site needs unique ports. The installer detects conflicts and suggests the next pair:

| Site   | Web port | DB port |
|--------|----------|---------|
| site1  | 8080     | 9080    |
| site2  | 8081     | 9081    |
| site3  | 8082     | 9082    |

### Limits

Each site container can be given limits, so one site cannot use up the machine:

| Option | Limits | Default |
|---|---|---|
| `--memory=SIZE` | memory, in Docker's syntax (`512m`, `1G`); swap is held to the same figure | none |
| `--cpus=N` | CPU, in cores (`1.0` is at most one core) | none |
| `--pids-limit=N` | processes and threads together; at least 128 | 512 for a new site |
| `--disk=SIZE` | disk, over all of the site's volumes but `backups` and `deploy` (`4G`, `500M`; at least 100M); only on a host that remaps user ids, see above | none |

Under load, sites already share the CPU evenly, whatever their ceilings. The limits are recorded in the site's run spec, so a rebuild keeps them; give an option again to change one, or `none` to lift it. `install.sh site-limits SITENAME [--memory=SIZE] [--cpus=N] [--disk=SIZE]` changes memory, CPU and the disk allowance on the running site without a rebuild (`sysadmin_tools/site_limits.sh`, the host agent's `site_limits` word, the node page's **Change a site's limits**); a flag left out keeps that limit, a memory change restarts the site, and lifting a memory limit or CPU ceiling takes a rebuild. A limit is refused before anything stops if Docker would refuse it, such as a CPU ceiling above the machine's CPUs. A bare-metal site has no container, so the options are refused there. With a memory budget, PostgreSQL, PHP's worker pool and the database connections between them are sized from it at every start. The capabilities above are not a limit and not in the run spec: every rebuild applies them to every site. See [Deploy and Upgrade](deploy_and_upgrade.md) for the run spec and the sizing.

### Each site's network

Every site container runs on a Docker network of its own, `SITENAME_net`, with a private IPv4 subnet and a private IPv6 /64. Each host numbers its site networks from 1 to 254. Network N is `10.250.N.0/24` and `fd00:250:N::/64`, on the host bridge `jsnetN`. `install.sh site` picks the lowest number nothing on the host already uses: no other site, Docker network, route (a VPN, a private network) or interface. It creates the network before it stops anything and records it in the run spec (`network=`, `bridge=`, `subnet=`, `subnet6=`), so a rebuild, rebase or move keeps it. A network found missing or different when a container is about to run on it is made again as the spec says. If a container is still attached to a different one, the run is refused instead.

A site's outbound traffic leaves through the host from the machine's one IPv4 address or its one IPv6 address. Docker translates both. Inside the container, `/etc/gai.conf` (written by `host_housekeeping.sh` at every start) makes the container use IPv6 wherever a destination has it. Without it, glibc puts IPv4 first from a private IPv6 address. Many providers do not charge for IPv6 traffic between machines, and to object storage, in the same data center.

A network is IPv4 only when the machine has no IPv6 route out, when Docker is older than 27 (the first version to carry a container's IPv6 out without a `daemon.json` setting), or when `daemon.json` sets `ip6tables` to `false`. The installer says which. Once the host can carry IPv6, the next rebuild gives the network its IPv6 subnet.

A site running on Docker's default network moves to its own network without stopping:

```bash
sudo maintenance_scripts/sysadmin_tools/move_site_to_own_network.sh SITENAME   # or --all
```

The script records the site's run spec if it has none, creates the network, connects the container to it and disconnects it from the default network. It then runs `host_housekeeping.sh` inside the container, so Apache trusts the new gateway and PostgreSQL admits the host from it. Apache bound its port before the container had IPv6, so it is started once more, under the supervisor's hold, to answer over IPv6 too. Published ports follow the container, and visitors are answered throughout. Running it again finishes a move that was interrupted. It refuses a site whose code is older than that housekeeping step, because on the new network such a site would log every visitor as the gateway. Apply the site's update first. `remove_account.sh` removes a site's network with its container.

A site's own network is also what the [outbound limits](#outbound-limits) name it by: a site still on Docker's default network shares `docker0` with every other such site and is not limited until it moves.

### What keeps a site running

A container's main process is its supervisor, `_site_supervisor.sh`. It starts Apache, then checks every 5 seconds that PostgreSQL, PHP-FPM, Apache and cron are running. When a site runs out of memory, the kernel kills its biggest process. When one of the four has been gone for three checks in a row, the supervisor clears whatever it left behind (a dead PHP-FPM master's workers, a dead Apache parent's children still holding port 80) and starts it again. Each restart is a line in the site's `logs/error.log` and in `docker logs`. `docker stop` stops all four cleanly, so PostgreSQL shuts down rather than being killed.

The container's health check runs the image's own copy of that script with `--check`, since it runs as root and the site's code is not the image's (see [A site whose code the web server could write](deploy_and_upgrade.md#a-site-whose-code-the-web-server-could-write)). A service the supervisor cannot bring back turns the container **unhealthy** after about 90 seconds; the host agent's `container_health` then restarts the container. This catches the case a page probe cannot: a dead cron leaves the site answering while its scheduled tasks stop.

A script that stops one of the four on purpose takes the hold first, and the supervisor restarts nothing while it is there:

```bash
mkdir -p /run/joinery && echo "who and why" > /run/joinery/supervisor.hold
```

The next container start clears it. `rebase_site_container.sh` holds the supervisor while it moves a database.

### Security fixes waiting

Every machine (a server, a container host) looks each hour for the security fixes it is waiting for. Host housekeeping installs `joinery-security-check.timer` (hourly, spread over a quarter of an hour), which runs `sysadmin_tools/security_check.sh run`. The same service also runs right after the nightly updates finish (it is `WantedBy=` and `After=` `apt-daily-upgrade.service`), so a fix the nightly run did not install is reported from a check taken after that run, and an hourly run that falls during the updates waits for them. The run fetches the package lists when they are over 45 minutes old (never waiting on another package run: a refresh the nightly updates hold is theirs, and the check then reads the lists as they are). A refresh counts only when every list was fetched: with one repository unreachable the check reads the lists as they are, records what did not answer and since when (`lists_error`, `lists_failing_since`), and tries again at the next look. It simulates a full upgrade, and records each package a security run would install: one from a `-security` pocket (Ubuntu's or Ubuntu Pro's), or from an outside repository `51joinery-platform-repos` names (Docker's appears in the simulation by its label, `Docker CE`), or, on a mail server, from the makers of rspamd, whose package source the Mailbox plugin lists (`53joinery-rspamd`). Each is recorded with its installed and candidate versions and when it was first seen waiting, and marked critical when it is PHP, Apache, OpenSSL, PostgreSQL or the kernel. A critical fix is installed at once: the check runs `install_security_updates.sh`, the run the nightly updates make, so every allowed fix goes in with it, and then looks again. The kernel is the exception, since it needs a reboot, which is a person's choice. With no critical fix waiting, fixes wait for the nightly run. The service may run for two hours, past the run's own bounds, so systemd never stops a package run part way. On a container host whose nightly replacement is on, the check also runs `site_refresh.sh check`, so the site containers' base is asked hourly too, and a critical fix for the base starts their replacement at once (`site_refresh.sh start`). So does a running site the base is ahead of on a critical package (`sites_behind` in the refresh state: a site on an older base whose own PHP, Apache, OpenSSL or PostgreSQL version is not the base's, read from its dpkg status), such as one that was stopped while the others were replaced and started since. After the check, networkd-dispatcher and unattended-upgrades are restarted where `needrestart` lists them on replaced code: needrestart's own rules leave both to a reboot, and both restart cleanly. Never while a package run is under way, since stopping unattended-upgrades stops the run it watches; the next hour does it then. Any other service needrestart leaves (dbus) owes a reboot, which the management node's Reboot When Quiet task takes. On a Docker host the check also records a newer Docker release series than the one installed (`docker_series`), which automatic updates never take; the management node raises `plane:docker_series` for it. The state is in `/var/lib/joinery/security-check/state` (`security_check.sh status`); the host report carries it as `security_pending`, beside `services_needing_restart` (what still runs code an update replaced). Every machine includes a developer's box: the publishing box, and a workstation serving its working tree. The timer runs as root, so it is installed only where everything it runs is the tree owner's alone: the owner the host converger trusts (`_tree_trust.sh`, the site's root-written `config/tree_owner`), root on a node and the developer's account on a developer's box, where the converger already runs that account's installers as root. A timer that would run from a tree another account can write is not installed, and one already on is stopped; the nightly replacement's timer follows the same rule.

On a Docker host (one whose sites run on Docker installed from Docker's repository, not on the site container engine), the nightly automatic updates take Docker's own fixes too: Docker, containerd and runc, where a container breakout would be fixed. Host housekeeping sets it up in three steps, each on every run. It turns on `live-restore` in `/etc/docker/daemon.json` (merged as JSON, every other key kept) and reloads Docker, so the sites' containers keep running while Docker restarts for an update, and reads the setting back from the running daemon. Docker's port helpers (`docker-proxy`) do restart with it, so a published port, which the host's Apache reaches each site through, stops answering for a few seconds (about 6 on a 1 GB test host). It pins the engine (`docker-ce`, `docker-ce-cli`, `docker-ce-rootless-extras`) to the release series installed, in `/etc/apt/preferences.d/joinery-docker-series.pref` (`Pin: version 5:29.10.*`, priority 990), since Docker keeps its containers across a restart only between versions of one series. Only then does it name Docker's origin in `51joinery-platform-repos`; a daemon.json that cannot take `live-restore`, or a daemon that does not report it, leaves the origin out and fails the run. `containerd.io`, which carries runc, is not pinned: its restart leaves the containers to their shims. A newer series is moved to by a person, in a quiet hour: stop the sites (`ids=$(docker ps -q); docker stop $ids`), `apt-get install docker-ce=VERSION docker-ce-cli=VERSION docker-ce-rootless-extras=VERSION`, then `docker start $ids`. The next housekeeping run pins the new series. The hourly security check records a newer series as `docker_series`, and the management node raises `plane:docker_series` until the host moves.

An update never restarts the agent. `needrestart`, which every package install and automatic update runs, restarts each unit one of whose processes still uses a library the update replaced, and the agent's jobs (a publish, a backup, an upgrade, the security update run itself) are its children. Host housekeeping writes `/etc/needrestart/conf.d/joinery-agent.conf` on every run where needrestart is installed, so needrestart lists the agent and leaves it running; the agent is one static binary that keeps itself current, and its children end with their jobs.

### When Ubuntu ships a fix

A site container's operating system (PHP, Apache, PostgreSQL, openssl and the libraries under them, all from Ubuntu's archive) is its image's, and nothing inside the container installs updates: the official Ubuntu image switches apt's daily run off. Everything a site keeps is on its volumes (code, vendor tree, scripts, database, uploads, config, the agent's identity), so its OS is patched by replacing its container with one made from a freshly built image.

On every container host, on the site container engine or on Docker, this runs every night. Host housekeeping installs `joinery-site-refresh.timer` (01:30 UTC, spread over half an hour, finished before the 03:00 backup window; a missed night is not run at boot), which runs `install_tools/site_refresh.sh run`:

1. **Check.** A throwaway container of the base image (`joinery-base:VERSION`, no volumes, 512 MB, only the three file capabilities apt's lists need) runs `apt-get update` and a simulated full upgrade. A replacement is due when anything would come from the release's `-security` pocket, or when this release's `install.sh` would build a different base (a new `BASE_IMAGE_VERSION`, or a changed server setup, which the base's `joinery.install_sh_hash` label records). Updates from `-updates` alone start nothing; the fresh build installs them too.
2. **Build.** The base is built fresh (`install.sh build-base --fresh --memory=2g`: Ubuntu's image pulled again, no cached layer, its steps held to 2 GB) at low priority while the sites serve. It needs 3 GB free where the engine keeps its images. A night whose check fails (a mirror down) builds nothing, and still replaces the sites already due on the current base.
3. **Replace.** Every running site whose image does not carry the current base's id (`joinery.base_id`, a label every site image gets), or was built with another start command or health check than the `_site_start.sh` and `_site_supervisor.sh` of the tree the timer runs from (`joinery.start`, the hash of the copies in the image), or whose container was made under another system call filter than the host's (`joinery.seccomp`, a label every site container gets), is replaced, one at a time, by `sysadmin_tools/recreate_site.sh`, each bounded to 45 minutes. On Docker this counts a site made before run specs (a running container whose `SITENAME` is its name, with no run spec): its replacement records its run spec first. A Docker host running no site builds no base. A site that is quiet or held stopped is never due; one running an upgrade, a backup, a restore or a scheduled task that lasts past two minutes, or whose agent has a job in hand, is passed over and stays due for the next night.

`recreate_site.sh SITE` replaces one site's container now (root on the host, or the **Replace** button beside the site container on its host's node page, the agent's `recreate_site` word). It refuses a site that does not answer now (its health check, or a page below 500), since its new container could not then be judged; an image built before the health check (Docker reports none) is judged by its answer alone, before the swap and when the site is put back on it. A site Docker made before run specs has its container's arguments recorded as its run spec first, once the container is known to be the site's own (`run_spec_adopt`, the step `install.sh site` takes); a container holding what a spec cannot carry (a bind mount, an extra capability, another network) is refused by name and nothing changes. It builds first, while the site serves: the image is made from this release's `Dockerfile.template`, start command, supervisor, host converger and vhost template, the site's own signed release manifest, and the PHP extension packages its code declares (asked of its `list_dependencies.php` inside the running site). Nothing from the site's volumes runs during the build. Every call into the site is bounded (a minute, 30 s for a health check) and so is the build (600 s). Then it stops, removes and runs the container from the site's run spec with its own environment, and waits up to three minutes for the container's health check to pass and its port to answer. A swap takes about ten seconds without an answer. The previous image is kept as `joinery-SITE:previous`; a new container that does not come up is removed and the site runs again on the previous image (exit 3, the failed image kept as `joinery-SITE:failed` and its last log lines in `/var/log/joinery/recreate/SITE.failed.log`). Exit 4 means neither came up and the site is down. While it works the site is marked as being replaced (`/etc/joinery/sites/SITE/replacing`): `restart_container`, `hold_container`, `install.sh site` and the agent's `container_health` leave it alone, and the host report says so. A mark over an hour old is not obeyed. A replacement killed or stopped part way (the agent's time limit, a stop, a reboot) leaves the mark and its environment file (`/etc/joinery/sites/SITE/recreate.env`, root's alone); run again on that site, `recreate_site.sh` puts it back on its previous image, with no build, when it does not answer (outcome `restored`), and clears the mark and replaces it as usual when it does. `install.sh site` and `remove_account.sh` hold the same lock for their runs, and `rebase_site_container.sh` refuses a site being replaced.

A replacement that is rolled back holds that site (`/var/lib/joinery/site-refresh/held/SITE`, naming the base, the start command and the system call filter of that try), and the run goes on with the others: one failure says "that site". A second site rolled back on the same base, or a site left down, says "the base" or "the host", and the run stops; while that stands, later nights only check. A site's hold is lifted by a new base (a later fix), a changed start command or a changed filter (a site left down stays held until it is replaced or cleared), by a successful **Replace** or `install.sh site` rebuild of it, or by `site_refresh.sh clear [SITE]`. A replacement that rolls back, by hand or at night, writes the hold itself.

The host report carries the last check and run (`site_refresh`): what was pending, the base's build time, the sites replaced with their seconds down, those passed over, and each hold (read from `held/` itself, so a lifted hold shows lifted at once). The node page shows it, says when a run is under way (`running`), and offers **Refresh now** (the agent's `refresh_site_containers` word, `site_refresh.sh start`): the nightly run started now under the timer's own service, refused where the timer is off. The management node raises `plane:site_refresh` for a site left down (critical), a replacement rolled back, a base that did not build, a host running site containers with no timer on, or a host whose check has not passed for two days. A timer that would run from a tree another account can write is not installed, and one already on is stopped. `site_refresh.sh status` prints the same on the host; the logs are in `/var/lib/joinery/site-refresh/logs`.

### Volume mounts

| Volume                 | Container path                | Purpose                |
|------------------------|-------------------------------|------------------------|
| `{site}_code`          | `.../public_html`             | Application code (what `upgrade.php` replaces) |
| `{site}_vendor`        | `.../vendor`                  | Composer packages      |
| `{site}_scripts`       | `.../maintenance_scripts`     | Maintenance scripts    |
| `{site}_postgres`      | `/var/lib/postgresql`         | Database files         |
| `{site}_uploads`       | `.../uploads`                 | User uploads           |
| `{site}_storage`       | `.../storage`                 | Stored files           |
| `{site}_config`        | `.../config`                  | Site configuration     |
| `{site}_backups`       | `.../backups`                 | Database backups       |
| `{site}_static`        | `.../static_files`            | Generated files        |
| `{site}_logs`          | `.../logs`                    | Application logs       |
| `{site}_cache`         | `.../cache`                   | Runtime cache          |
| `{site}_sessions`      | `/var/lib/php/sessions`       | PHP sessions           |
| `{site}_apache_logs`   | `/var/log/apache2`            | Apache logs            |
| `{site}_pg_logs`       | `/var/log/postgresql`         | PostgreSQL logs        |
| `{site}_agent`         | `/etc/joinery-agent`          | The site's agent configuration |
| `{site}_deploy`        | `.../deploy`                  | An upgrade's staging and the previous code |

The image fills the three code volumes only the first time; after that they hold whatever release the site last upgraded to.

## Bare-Metal Deployment

### One-time setup

```bash
sudo ./install.sh server
```

Makes the host's [data root](#the-data-root) and mounts PostgreSQL's, Postfix's and rspamd's directories from it (`--data-root=SIZE|DEVICE` gives its first size or a device), then installs and configures PHP (8.5 on Ubuntu 26.04), Apache (with `mod_rewrite`), PostgreSQL, Composer, Certbot, UFW, fail2ban, SSH hardening ([SSH login](#ssh-login)), and unattended security updates. Beside PHP's `gd` it installs `libjpeg-turbo-progs`, whose `djpeg` lets the site decode a large JPEG already shrunk to the sizes it needs (about 15 MB for a 24-megapixel photo instead of 92; see [Photo System](photo_system.md#how-sizes-are-made)); the same step runs inside the base image build. The package is also declared in root `composer.json` (`extra.joinery-system-packages`), so the dependency resolver installs it at every other root moment too — container start, `install.sh site`, and `upgrade.php` on a node that was installed before it was declared. Without it a site still works, decoding large JPEGs in full.

#### SSH login

Joinery is intended to have the entire OS to itself and to run sealed. `install.sh server` and `install.sh docker` end with SSH login to the machine turned off for every account, and say so before anything else:

```
NOTE: Joinery is intended to have the entire OS to itself and to run sealed.
At the end of the install, ssh login to this Linux OS will be disabled.
To keep ssh login, stop here and run the install again with --keep-root-login.
Type 'Confirm' to continue.
```

Typing `Confirm` (in any letter case) goes on. Anything else stops the install with nothing changed. With `-y`, or with no terminal, the note is printed and the install goes on without asking. Where root has no password, the note adds that the machine's console will not let you in either. The note is not shown with `--keep-root-login`, or inside a container.

Both commands harden sshd the same way. `MaxAuthTries 3`, empty passwords refused and idle-session timeouts are applied every time. The installer creates no account and copies no key:

| What the installer finds | What it does |
|---|---|
| Running under `sudo` from an ordinary account | Sets `PermitRootLogin no` and `DenyUsers *`: nobody logs in over SSH, that account included. |
| Running as root (with keys or only a password) | The same. Your provider's web console still logs in as root where root has a password, since it is not SSH. |

`--keep-root-login` keeps SSH login, under these rules:

| What the installer finds | What it does |
|---|---|
| Running as root, and `/root/.ssh/authorized_keys` has keys | Sets `PermitRootLogin prohibit-password`: root keeps its key login and loses password login. |
| Running under `sudo` from an ordinary account | Sets `PermitRootLogin no`. That account keeps its own key and sudo. |
| Neither — root reached by password, no key installed | Leaves `PermitRootLogin` as the machine has it and says so; fail2ban (three failures in ten minutes, banned for an hour) limits guessing. |

The settings are written to `/etc/ssh/sshd_config.d/00-joinery-root-login.conf`: `PermitRootLogin no` and `DenyUsers *` on a sealed machine, the one `PermitRootLogin` line on a kept one. sshd takes the first `PermitRootLogin` it reads, and Ubuntu's `sshd_config` includes that directory first, so a file there is what takes effect. Where `sshd_config` has no such `Include`, the same lines go first in `sshd_config` itself, between `# joinery install: begin` and `# joinery install: end`. `sshd -t` checks the result before SSH restarts, and a configuration sshd refuses is put back as it was. Commands later in the same SSH session keep running; the change applies to the next login. Every run takes its earlier file or block away before writing, so the last run decides: running the installer again with `--keep-root-login` reopens SSH on a sealed machine, and running it again without the flag seals a kept one.

To let SSH in again on a sealed machine without the installer, from the provider's console: remove `/etc/ssh/sshd_config.d/00-joinery-root-login.conf` (or the block in `sshd_config`), then `systemctl restart ssh`.

A machine a management node provisions installs itself from its first boot by the same installer, with the same default: it ends with every account refused over SSH, and is reached through its agent. Before the installer runs, the first boot writes `/etc/ssh/sshd_config.d/00-joinery-agent-managed.conf` (password login off; root login off, or by key only when root keys were given). Where root keys were given, the installer finds that file reading `PermitRootLogin prohibit-password` and treats the run as one with `--keep-root-login`, so root keeps its key login and no account is refused. Nobody holds the root password the machine was made with; the provider's console opens it after a password reset there.

#### fail2ban and the real client address

`maintenance_scripts/install_tools/host_housekeeping.sh` is the one implementation of "fail2ban is configured". It is a core host installer, so it runs at install, on every converge of the host timer (`_plugin_installers_start.sh`, `CORE_INSTALLERS`), through the runner alone with `sudo bash /var/www/html/SITE/maintenance_scripts/install_tools/_plugin_installers_start.sh --only=host_housekeeping.sh` (the same lock and ownership check the timer's run gets, nothing else run), on a machine with no site through the agent's support bundle (`_plugin_installers_start.sh --machine`, see [deploy_and_upgrade.md](deploy_and_upgrade.md)), and by hand:

```bash
sudo bash /var/www/html/SITE/maintenance_scripts/install_tools/host_housekeeping.sh
```

What it leaves behind, every time: `/etc/fail2ban/jail.d/joinery-sshd.local` (the SSH jail: three failures in ten minutes, banned for an hour) and, where Apache is installed **and logs the real client** (the `mod_remoteip` step below is in place), `jail.d/joinery-apache.local` (`apache-auth`, `apache-badbots`, `apache-noscript`, `apache-overflows`, each on the file backend and watching `/var/www/html/*/logs/` — a site's `access.log`/`error.log` and a Docker host's `proxy_access.log`/`proxy_error.log` — as well as `/var/log/apache2/`). Both are written whole, never appended to. Without the remoteip configuration an Apache log names the peer, which behind Cloudflare is an edge, so the Apache drop-in is removed rather than written and the output says why; the SSH jail is configured regardless. A `/etc/fail2ban/jail.local` that is `jail.conf` followed only by section headers, `enabled` lines and a ban policy (`bantime`, `findtime`, `maxretry`) for jails the drop-ins carry is deleted — that is a copy-and-append "enable fail2ban" in any wording, it repeats sections `jail.conf` already declares, and fail2ban 1.0.2 refuses to start on a repeated section; one with any other content is left alone and named in the output, with a warning when it repeats a section itself. The script then **proves** the service: it exits non-zero, with the journal's last lines, when `fail2ban` is not active afterwards or the `sshd` jail does not answer. SSH posture (`PasswordAuthentication`, `PermitRootLogin`) is read from `sshd -T` and reported, never changed.

The range list is read from the site tree the script lives in (`SITE_ROOT/public_html/includes/cloudflare_ip_ranges.txt`). On a Docker host, whose site trees are inside the containers, run it from a checkout of the code or name the tree: `sudo bash host_housekeeping.sh "" /path/to/checkout`.

A jail bans whatever address the log names, so the log must name the real client, and must name it **only when every hop between the client and Apache is a proxy we know**. The same script enables `mod_remoteip` with `conf-available/joinery-remoteip.conf`: `X-Forwarded-For` is trusted from Cloudflare's published edge ranges (`public_html/includes/cloudflare_ip_ranges.txt`, the one list `SessionControl` also trusts a `CF-Connecting-IP` from) and, inside a container, from the host's reverse proxy, which arrives from the gateway of the site's network (IPv4 and IPv6, read from the container's routes at every start); the `combined` and `vhost_combined` log formats record that resolved client (`%a`). A forged forwarding header on a direct connection stops at the untrusted peer, so a ban can never be steered onto a third party. The Docker host's proxy vhost tells the container the client its own `mod_remoteip` resolved, as the whole of `X-Forwarded-For`. Behind an edge a ban is inert (the connections come from the edge); on a directly reached site it lands on the attacker.

The same file tells PHP whether a request's connection came from one of those proxies, because once `mod_remoteip` has put the client in `REMOTE_ADDR` PHP cannot see the peer: it sets `JOINERY_FORWARDER_KNOWN` on every request and `JOINERY_FORWARDER_TRUSTED` when the connection's address differs from the client's, which only a trusted proxy can bring about (`SetEnvIfExpr` on `CONN_REMOTE_ADDR`). `LibraryFunctions::isSecure()` believes `X-Forwarded-Proto`, `X-Forwarded-Ssl`, `X-Forwarded-Port` and `Forwarded: proto=` only then, or from a loopback peer or a Cloudflare edge still in `REMOTE_ADDR`; a client's own header on a direct connection is ignored, so it cannot change the scheme the site records (`protocol_observed_scheme`) or the Secure flag on its cookies. Where no configuration sets `JOINERY_FORWARDER_KNOWN`, PHP cannot tell a proxy from a client and believes the headers from anyone; host housekeeping writes the file on every converge and at every container start.

#### HTTP/2 for visitors

The Apache a visitor's browser connects to answers HTTP/2 over TLS, so a page's ten to twenty files travel over one connection at once. The same script writes `conf-available/joinery-http2.conf` (`Protocols h2 http/1.1`, `H2MaxSessionStreams 20` and `H2WindowSize 1048576`, inside `<IfModule http2_module>`), enables it with `mod_http2`, checks that Apache accepts the configuration and reloads it; a configuration Apache refuses is put back and the run fails. One connection carries at most twenty requests at once and each holds a PHP worker; a request past twenty waits in the browser. An upload may run 1 MB ahead of what Apache has read: a browser sends one such window per round trip, so the window sets an upload's top speed (about 10 MB a second on a 100 ms link), and it is also the most one request can make Apache hold unread. Ubuntu's own `mods-enabled/http2.conf`, which also offers HTTP/2 without TLS (`h2c`), is taken out on every run, so port 80 answers HTTP/1.1 only. The file is server-wide: a single site's vhost and every proxy vhost on a Docker host are covered by it, and neither vhost template names a protocol.

It applies where Apache runs the event worker model (`mods-enabled/mpm_event.load`), which every install sets up. A site container is left on HTTP/1.1: the host's proxy speaks HTTP/1.1 to it, so `mod_http2` is not loaded there. A browser's websocket (the document editor's) opens its own HTTP/1.1 connection.

Apache names no version and no operating system: the same script writes and enables `conf-available/zz-joinery-banner.conf` (`ServerTokens Prod`, `ServerSignature Off`) on every run, on a server and in a site container alike.

#### Uploads and PHP workers

Apache receives an upload whole before it asks PHP, so a slow one, from anyone, holds no PHP worker: a small site has five or six, and that many slow uploads would otherwise stop it. The same script writes and enables `conf-available/joinery-uploads.conf` with `mod_charset_lite` on every server. It covers the requests PHP-FPM answers there or, on a machine whose sites run in containers, every request its Apache passes on to them: a site in a container gets each upload whole, at the speed of the machine, and its own Apache needs none of this. A machine that serves a PHP site of its own and passes requests on to containers as well gets the first form only: a slow upload to one of those containers holds a PHP worker there. If Apache refuses the configuration, the previous one is put back and the run fails. The switch is `proxy-sendcl`, which Apache honours only while a filter that could change the body's length is in place: `XLATEIN`, with no character set named, is that filter and changes nothing.

Uploads that wait have a ceiling. Up to 16 KB of one is held in Apache's memory and the rest in a file in `/tmp`, which Ubuntu keeps in memory. So the script also writes a drop-in for Apache's service (`/etc/systemd/system/apache2.service.d/joinery-uploads.conf`) that gives Apache a `/tmp` of its own, 15% of memory, and a `/var/tmp` it cannot write, because Apache tries that next. When it is full Apache refuses every body over 16 KB with a 500, a long page or mail saved from an editor as much as a file, and somebody who wants to can keep it full. Pages, sign-in, short forms, PHP and the machine's own `/tmp` go on as they are. The script first proves on a small program that the machine can make such a mount; putting the drop-in on then takes one restart of Apache. If either fails, everything is put back, the run fails, and it is tried again a day later (`/var/lib/joinery/apache-uploads-refused`). `joinery-uploads.conf` is enabled only while the drop-in holds.

A request from outside the machine may carry 64 MB at most (413 past it) and must state its length (411 without one). A form's limit is 32 MB (`post_max_size`, which does not bound the `PUT` that carries a Drive piece), and Drive sends 8 MB pieces (`drive_upload_chunk_bytes`, 64 MB at most). A connection the machine makes to itself, as the document editor does, has neither rule. `tests/integration/slow_upload_gate.sh` runs the file in a real Apache and PHP-FPM, and fills a small `/tmp` to see that only uploads are refused.

#### What is switched off

Ubuntu enables more of Apache and PHP than a Joinery site uses, and the same script switches the rest off on every run:

- **Apache modules:** folder listings (`autoindex`), choosing a file by the visitor's language (`negotiation`), password files (`auth_basic`, `authn_file`, `authz_user`, `authn_core`) and Apache 2.2's access rules (`access_compat`). A group that a configuration on the machine uses stays on; the run says which.
- **Apache settings:** the CGI folder (`serve-cgi-bin`), Ubuntu's shared JavaScript (`javascript-common`), its translated error pages, and `.htaccess` in every folder under `/var/www`.
- **PHP extensions, for web requests only:** `calendar`, `ftp`, `readline`, `shmop`, `soap`, `sysvmsg`, `sysvsem`, `sysvshm` and `xsl`. The command line keeps them. One that `composer.json` or an approved plugin declares (`requires.extensions`) stays on.

`conf-available/joinery-timeouts.conf` drops a visitor who stops reading or sending after 2 minutes (`Timeout 120`) and gives PHP 5 minutes to start answering (`ProxyTimeout 300`), which a long admin page needs. `conf.d/99-joinery-web.ini` sets `cgi.fix_pathinfo = 0`, so PHP runs the file it is asked for or none. Apache's status page stays on, for the machine itself only: the agent reads it.

**A machine that serves another program's site too** (a website whose folder has an `.htaccess` or an `index.php` and no `serve.php`) keeps the modules, `.htaccess` and the PHP extensions as they are, and the run names that folder. Its rules may be in `.htaccess` files, which Apache's test of its configuration does not read. One added after the rest was switched off needs them back once: `a2enmod`, `phpenmod`, and `AllowOverride All` in a `<Directory>` block for its own folder.

#### What Apache serves from a site's folder

`public_html` and `static_files`, and nothing else. A site's folder also holds its settings, keys, logs, backups and private uploads, and any website of the machine whose own folder lies above it would serve them. Three things keep them in, on every run:

- **Ubuntu's default sites are off** (`000-default`, `default-ssl`). They serve `/var/www/html` to whoever asks for the machine by its address. One that somebody changed stays on, as does one with pages of somebody's in that folder or one below it, and the run says why.
- **A request no website claims gets an empty folder**, `/var/www/unmatched`, from a block at the end of `apache2.conf`. Without it Apache serves `/var/www/html`. An owner's own `DocumentRoot` outside any website is kept.
- **Each site's folder is refused to every website** (`conf-available/joinery-site-folders.conf`), and the site's vhost opens its two.

A website or alias of an owner's own that serves something else inside a site's folder needs a rule of its own that opens it, in that website or for the whole machine, directly in the `<Directory>` block:

```apache
<Directory /var/www/html/SITE/pictures>
    Require all granted
</Directory>
```

Where one has none, the refusal would close it, so that site's folder is left out and the run names what is missing the rule. Any directive that names something inside the folder counts, logs and certificates aside; for one the script does not know, the run names the directive, and a rule is right only if it does serve what it names. Another program's folder is never closed.

#### A Hetzner server's network settings

On a server whose cloud-init names Hetzner as its source, the same script writes `/etc/cloud/cloud.cfg.d/91-joinery-network-once.cfg`, which has cloud-init take the network settings once, when the server is new, and not at every boot. Hetzner's default asks again at each boot over the network card's first name, while the saved settings rename that card to `eth0`; when the two meet, cloud-init crashes and the server comes up with cloud-init units failed. An IPv4 address moved to the server still arrives, by DHCP. A server made from this one's disk asks once for itself. On a server whose source is any other provider the file is removed, so a disk carried elsewhere takes its network settings at every boot. An IPv6 address changed by hand at Hetzner is set on the server by hand too.

#### What the kernel loads for an unprivileged process

Any process can make the kernel load a module: by opening a socket of a family or protocol not loaded yet, by naming a netlink family, or by giving a terminal a line discipline. On a shared Docker host that process can be a stranger's PHP, and every module it loads is kernel code every site can then reach. The same script keeps that surface small on every machine (Docker host or server; never inside a container, whose kernel is the host's), on every run:

- `/etc/modprobe.d/joinery-rare-modules.conf` refuses, with `install NAME /bin/false` and `blacklist NAME`, the rare protocol modules no site and no machine here uses: SCTP, DCCP, RDS, TIPC, CAN, Bluetooth, AppleTalk, AX.25, X.25, ATM, L2TP, PPPoE, KCM, SMC, RxRPC and others, TLS done in the kernel (`tls`; Apache, Postfix and PHP do TLS in their own code), and the `n_gsm` and `n_hdlc` line disciplines. One already loaded and held by nothing is unloaded; one in use is named in a warning and stays until the next boot. Drivers for some network cards are built on `tls` (`mlx5_core`, `bonding`, `nfp`, `cxgb4`, `funeth`), so a machine where a loaded module holds `tls` keeps it off its own list, and the run names the module; a machine that gains such a card or a bonded interface afterwards has `tls` refused; load it past the refusal and then the driver (`modprobe -i tls`, then `modprobe bonding` or the card's driver) and run the script, which then keeps `tls` off that machine's list. The list is `RARE_MODULES` in `_kernel_settings.sh`, and the host report says whether a machine holds it (`never_load`). Left off on purpose: WireGuard, IPsec's `xfrm_user` (Docker holds it on a Docker host), `ip_vs`, `nbd`, Open vSwitch (a server's owner may run them), `af_alg`, which `cryptsetup` uses, and `vsock`, which a virtual machine's own hardware loads.
- `/etc/sysctl.d/99-zz-joinery-kernel.conf`, named to sort after every sysctl.d file the distribution ships so that boot applies it last (Ubuntu's `99-protect-links.conf` sets `fs.protected_fifos = 1`), sets `dev.tty.ldisc_autoload = 0` (no line discipline loaded for a process without `CAP_SYS_MODULE`), `kernel.unprivileged_bpf_disabled = 1`, `kernel.dmesg_restrict = 1`, `vm.unprivileged_userfaultfd = 0`, `kernel.kptr_restrict = 2`, `net.core.bpf_jit_harden = 2`, `kernel.perf_event_paranoid = 4`, `kernel.yama.ptrace_scope = 1`, `kernel.kexec_load_disabled = 1`, `kernel.apparmor_restrict_unprivileged_userns = 1`, `kernel.randomize_va_space = 2`, the four `fs.protected_*` settings (symlinks and hardlinks 1, regular files and FIFOs 2) and `fs.inotify.max_user_instances = 2048`, which every site's `www-data` shares where user ids are remapped (one host uid). Most match Ubuntu's own defaults; they are pinned so a distro change or a hand edit cannot loosen a shared kernel quietly. `kernel.modules_disabled` is not set: Docker loads bridge and netfilter modules when a site's network is made. `kernel.kexec_load_disabled` cannot be undone until the next boot, and kdump loads its crash kernel with kexec, so a machine where root has written `/etc/joinery/kdump_allowed` leaves it out of that file: `joinery-kexec-lock.service`, ordered after `kdump-tools.service`, sets it once the crash kernel is loaded, and each housekeeping run loads a missing crash kernel while kexec is still open, then locks it. Only a developer's workstation that needs crash dumps has the file; removing it removes the unit and puts the setting back in the boot file.
- `/etc/sysctl.d/99-security.conf` holds the network settings: loose reverse-path filtering (a packet from a source no route leads to is dropped), no ICMP redirects accepted or sent, no source routing, martians logged, broadcast pings ignored, SYN cookies.

Each file is applied when written, and the run warns when the running kernel reads another value. Between runs the host converger's every-minute tick reads each pinned setting from the running kernel and writes back any that differs (a later sysctl file, a hand `sysctl -w`), logging `KEY was LIVE; put back to WANT` to its journal. A setting the kernel refuses stays loose, and the host report raises it. A boot starts the settings held on the machine's own network interface at the kernel's values until the converger's first run, two minutes later, so a host report from a machine's first 10 minutes after a boot raises nothing about any pinned setting.

Every one of these files is written whole; a change belongs in `host_housekeeping.sh`. `/etc/modprobe.d/blacklist-rare-network.conf` beside them is kmod's own config file, and is kept exactly as kmod ships it: apt holds back an update to a package whose config file was changed on the machine.

### Create a site

```bash
sudo ./install.sh site SITENAME DOMAIN_NAME [OPTIONS]
```

Common options:

- `--admin-email=ADDRESS` — the admin account's address. Set at the same moment as its password, so the only account on a new site is recoverable by email from the start. Omitted, the account has the username `admin` and no address. An address whose domain has no mail and no website is refused: the account stays username-only with its own new password, the install says why the address was not set, and `config/admin_credentials.txt` names the username to sign in with.
- **Admin email and password at a keyboard.** Run at a terminal without `-y`, `site` asks for the admin account's email address (optional; it answers `--admin-email` when that is not given, and sign-in then takes the address or `admin`) and its password (username `admin`, required, at least 8 characters). A password typed there is kept: nothing is written to disk and no change is forced at first sign-in. Run unattended (`-y` or no terminal) with no password given, the install generates one, writes it to `config/admin_credentials.txt` (root-only) and the site asks for a new one at first sign-in, so the copy in that file stops working.
- `--admin-password-stdin` — the admin account's first password is one line on standard input, shown to its owner elsewhere, so the site asks for a new one at first sign-in. It never appears in argv. Refused with `--dormant`. The management node uses it when a host's agent installs a new site (`site_create`).
- `--new-site-only` — a new site in a container and nothing else, which is what a host's agent passes on a shared host, where a name already in use is another customer's site. A name this host already has (its container, its run spec or any of its volumes), a domain another site's proxy file serves, a port in use, and a container engine that does not answer are each refused with nothing changed. The install is marked unfinished in `/etc/joinery/new-site/SITENAME` from the moment its name is proved free until it ends: a run that fails removes what it made (`remove_account.sh`), and a run that was killed leaves the mark beside its remains, so the next `--new-site-only` run of that name removes them and starts clean. Remains with no mark are a site and are never touched; any other install of the name drops the mark.
- `--activate THEME` — activate a specific theme after install
- `--with-test-site` — create a companion test site (bare-metal only)
- `--upgrade-server=URL` — fetch the code from somewhere other than the release site (see [Where a site gets its upgrades](#where-a-site-gets-its-upgrades))

The installer:

1. Verifies prerequisites (Apache, PHP, PostgreSQL).
2. Deploys code to `/var/www/html/{sitename}/`.
3. Runs `_site_init.sh` to create directories, configure `Globalvars_site.php`, create the database, load the schema, record where upgrades come from, install Composer deps, install the default plugin bundle, and create the Apache VirtualHost.
4. Optionally creates a test site.
5. Verifies the site responds.

### What a new site comes with

A fresh install is not the bare platform. Drive and the personal calendar are core and always present; on top of them the installer turns on a **bundle** — a named set of plugins declared in `install_bundles.json` at the `public_html/` root.

The default bundle is `personal`: mail and the AI assistant, which together with Drive and Calendar make the deployment a self-hosted replacement for the everyday Google tools. Everything else — events, commerce, bookings, the password vault, DNS filtering, server management — is installed from `/admin/admin_plugins` when it is wanted.

Both bundled plugins arrive installed and unconfigured, and each needs the owner to supply something before it does anything: mail needs MX and DKIM records and an outbound provider, the assistant needs a model provider.

```bash
# choose a different bundle at install time
JOINERY_INSTALL_BUNDLE=personal sudo ./install.sh site <sitename> <yourdomain.com>

# or apply one to an existing site
sudo php /var/www/html/{sitename}/maintenance_scripts/sysadmin_tools/install_bundle.php --list
sudo php /var/www/html/{sitename}/maintenance_scripts/sysadmin_tools/install_bundle.php --bundle=personal
```

The upgrade source's published-archives manifest (`DeploymentHelper::fetchReleaseManifest`) says which of the bundle's plugins it has. Each one that is not on disk is downloaded by `PluginManager::refreshFromUpstream()`, which checks the package against the site's release keys before it is placed; one that does not arrive, or is refused, is not switched on. A plugin that was on disk before the run stays as it is when nothing newer comes. A failure to read the manifest that can pass (no connection, a timeout, a 5xx, a 429, an answer that is not the manifest) is asked again three times, 5, 15 and 30 seconds apart. A bundle that still does not install leaves a working site without those plugins, and is recorded as `plugins=failed:` in `install_services.txt` (below): which plugins, why, and the command that runs it again. The command is safe to re-run, and a run that installs the whole bundle rewrites the record to `plugins=done:` (`InstallReport::settle`), so the Welcome step stops reporting it.

### Services set up at install

Three things the setup wizard would otherwise ask for can be handed to `install.sh site` in the environment, on every path (bare metal, Docker, the StackScript). `_site_init.sh` honours them on fresh installs, after the plugin bundle, and none is a condition of the install: a failure is recorded and the wizard asks for that one again.

| Variable | What it does |
|---|---|
| `JOINERY_MAIL_API_KEY` (+ `JOINERY_MAIL_PROVIDER` to name the provider, else detected from the key; `JOINERY_MAIL_FROM`, default derived from the admin address on the site's domain) | Email is set up by `utils/install_mail_provider.php`, the wizard's own ceremony: From address, the owner's mailbox, the domain registered at the provider where its API allows, its mail records published through the kept DNS credential, the provider asked to verify. The wizard then opens on the delivery proof. |
| `JOINERY_BACKUP_BUCKET` + `JOINERY_BACKUP_KEY_ID` + `JOINERY_BACKUP_KEY` (+ `JOINERY_BACKUP_PROVIDER`, any provider in `StorageProvider`, default b2; `JOINERY_BACKUP_REGION` or `JOINERY_BACKUP_ENDPOINT` where the provider asks for one) | `utils/install_backup_target.php` creates the target, tests it, and makes it the scheduled one. The recovery key stays the wizard's. |
| `JOINERY_DNS_CREDENTIAL` | The JSON `utils/install_dns_credential.php` takes, e.g. `{"driver":"linode","credential":{"access_token":"…"}}`, kept for the one publish of the mail records and deleted on use. |

```bash
JOINERY_MAIL_API_KEY=api-… \
JOINERY_BACKUP_BUCKET=joinerybackups JOINERY_BACKUP_KEY_ID=… JOINERY_BACKUP_KEY=… \
sudo -E ./install.sh site <sitename> <yourdomain.com>
```

Outcomes land in `{site root}/config/install_services.txt` (`mail=`, `backup=`, `dns_credential=`, and `plugins=` when the bundle did not install; each `done:`, `failed:` or `skipped:`; `640 root:www-data`, no secrets), which the closing summary reads and the setup wizard's Welcome step shows (`InstallReport`) — on a Linode StackScript deploy the closing summary is never seen, so the wizard is where the owner learns what the keys they handed over did; the first-task email notice is printed only when email was not set up. In a container, every `JOINERY_*` input `_site_init.sh` reads crosses from one list in `install.sh` (`SITE_INIT_ENV_INPUTS`) as a root-only file, `/etc/joinery/first_boot_inputs`, which `install.sh` puts into the container after it is made and before it starts; `_site_init.sh` reads it and deletes it once the site's config is written. None of it is the container's environment, which the engine keeps for the container's life and hands to every command run in it; `run_spec_save_env` drops the same names when a rebuild carries a container's environment over. Each tool is CLI-only, reads only the environment, and can be run by hand on an existing site.

`JOINERY_INSTALL_BUNDLE=none` installs no plugins. Bundles are flat lists and never extend one another — they are alternative products rather than layers, so each names everything it wants.

### Where a site gets its upgrades

Two separate things, which the installer keeps in agreement:

- `--upgrade-server=URL` tells *this run* where to fetch the archive from. It defaults to `https://getjoinery.com`, the release site.
- `upgrade_source`, a setting on the finished site, tells `upgrade.php` where to fetch from every time after.

`_site_init.sh` writes the second from the first, so whatever a site was installed from is what it upgrades from. Nothing to configure and nothing to keep in sync: pass `--upgrade-server` and both follow, leave it off and the site tracks stable releases.

### Directory layout

```
/var/www/html/{sitename}/
├── public_html/      # Application code
├── config/           # Site configuration
├── uploads/          # User uploads           (mounted from /srv/joinery/sites/{sitename}/uploads)
├── static_files/     # Generated files        (mounted from the data root, as uploads)
├── storage/          # Stored mail and files  (mounted from the data root)
├── backups/          # Database backups       (mounted from the data root)
├── logs/             # Application logs       (mounted from the data root)
└── cache/            # Page cache             (mounted from the data root)
```

On a host with no data root the folders are ordinary directories in the site directory.

## Outbound Limits

Every install limits what its sites can open toward the outside, so a hacked plugin cannot turn the server into a scanner or a flood. Real use never meets these limits. For each site, at the built-in figures (see [The figures](#the-figures) to change them):

- **New connections:** 20 a second, in bursts of up to 100. An opening over the rate is dropped, and the site's own TCP sends it again a second later, so a short burst is slowed rather than refused. Only a sustained one fails.
- **Connections open at once:** 256.
- **UDP:** none. A site's only UDP is its name lookups, and those go to the host's own resolver, never out as the site's packets. Nothing in the platform uses UDP for anything else, and a container keeps time from the host's clock.
- **Speed:** 200 Mbit/s for everything the site sends, its visitors' downloads included. A month flat out at that speed is about 65 TB, so a runaway site's cost is bounded while someone looks; the transfer watch is what says it is happening.

One limit covers IPv4 and IPv6 together. The limits are a firewall table of their own, `joinery_limits` (nftables, `inet`), beside Docker's rules and the multi-tenant walls. A packet any of them drops is dropped.

- **On a Docker host,** each site is matched by its own network's bridge (`jsnetN`, see [Each site's network](#each-sites-network)), on the traffic the host forwards from it.
- **On a bare-metal server,** everything the web server's user (`www-data`) opens is limited as one, except over loopback, so the site's own database and the local resolver are never touched.
- **What is not limited:** connections a site's visitors open to it, and the machine's own traffic (the host agent, updates, the host's proxy). The replies to visitors count toward the site's speed only.

The speed is held by traffic shaping (`tc`), where the site's traffic is its own:

- **On a Docker host,** a visitor's download leaves the machine from the host's proxy, not from the site's network, so the ceiling sits where the site's traffic enters the host. What arrives on the site's bridge is redirected to a device of its own (`ifb`, `jifbN` for `jsnetN`) that holds it to the ceiling. Replies to the proxy and connections the site opens itself both pass through it. So do the host's own reads of the site's database over its loopback-published port.
- **On a bare-metal server,** the firewall table marks what the web server's user sends, and each interface a default route leaves by redirects the marked packets to one device, `jifbweb`. Apache's replies to visitors carry its user, so downloads are held to the ceiling. Nothing else on the machine passes through it.
- **Uploads to a site** are inbound and are never shaped.

Each device queues fairly (`fq_codel`), so a site's pages stay quick while it sends at its ceiling.

`install.sh docker` and `install.sh server` install the limits as the host's `joinery-limits` unit, run at boot after Docker and every five minutes by `joinery-limits.timer`. `install.sh site`, `move_site_to_own_network.sh` and `remove_account.sh` run the unit when a site arrives, moves or goes. A run that would change nothing leaves the table as it is. A run that changes it replaces it in one step and carries each site's drop count over. Every run puts back any part of the speed ceiling that is missing, such as a site's bridge made again by a rebuild, and takes out what belongs to a site that is gone. If `tc` refuses part of the ceiling, the connection limits stay in force, the unit fails, and the node page says the ceiling is not in force for every site.

The limits depend on the host's resolver being a loopback address, which it is on Ubuntu (`systemd-resolved`, `127.0.0.53`). Were `/etc/resolv.conf` to name an outside resolver, Docker would forward a container's lookups from the site's own network, and dropping its UDP would break them. So the unit checks first. It refuses with the reason, removes its table and fails, and the host report shows the limits as not in force.

```bash
sudo joinery-limits status   # what is in force, for which sites, and each one's drops
sudo joinery-limits show     # each figure, the machine's and each site's
sudo joinery-limits off      # every limit off on this machine, UDP drop and speed ceiling included
sudo joinery-limits on
```

`--no-outbound-limits` on `install.sh docker` or `install.sh server` installs them off. The choice lives in `/etc/joinery/outbound_limits.json` (`"enabled": false`), which only root writes. Running the installer again keeps it.

The installed `joinery-limits` is a copy of `outbound_limits.sh`. Host housekeeping, which runs on every converge, brings the copy up to the release on the machine when that release's is newer, and runs the unit then, so an upgrade carries the limits' new behaviour without a reinstall. It never takes a copy back to an older release.

### The figures

The figures live where only root writes, at two levels:

- **The machine's,** in `/etc/joinery/outbound_limits.json`: `ceiling_mbit` (a number, or `"off"`), `conn_rate`, `conn_burst` and `open_conns`, and `set_by` (`"plane"` when a management node set them). A figure the file does not hold is the built-in one.
- **A container site's own,** in its run spec beside `--memory` (`outbound_ceiling`, `outbound_conn_rate`, `outbound_conn_burst`, `outbound_open_conns`, and `outbound_set_by=plane` when a management node set them), so a rebuild, rebase or move keeps them. A site with none has the machine's. On bare metal every site sends as the web server's user, so the machine's figures are the sites'.

A site is told a management node set its figures when it set the machine's or that site's own; a site's own figures changed by hand on the machine drop the mark. While the limits are off, `joinery-limits show` and the host report keep the figures that turning them on puts back.

A figure that is not one (a hand edit) is passed over for the one below it, with a warning in the unit's journal.

Set them at install time:

| Flag | Sets | Built in |
|---|---|---|
| `--outbound-ceiling=MBIT` or `=off` | the speed ceiling | 200 |
| `--outbound-conn-rate=N` | new connections a second | 20 |
| `--outbound-conn-burst=N` | the burst above it | 100 |
| `--outbound-open-conns=N` | connections open at once | 256 |

On `install.sh docker` and `install.sh server` they are the machine's. On `install.sh site` they are that container site's own, and a rebuild without the flag keeps the figure; `default` takes one back to the machine's. A bare-metal site refuses them. `install.sh site` also takes `--outbound-notice-gb=N`, the first figure of the site's monthly transfer notice (`outbound_monthly_notice_gb`), a setting the site's admin can change. `install.sh site --beta-root-access` is accepted and does nothing.

Change them later without a reinstall:

```bash
sudo joinery-limits ceiling 500                  # the machine's ceiling
sudo joinery-limits ceiling off --site=<sitename>    # one container site's
sudo joinery-limits conn-rate default            # back to the built-in figure
sudo joinery-limits set --ceiling=300 --open-conns=512 --site=<sitename>
```

Each writes the host file, or the site's run spec through the same helper `install.sh site` uses, and runs the unit.

**A site can lower its speed ceiling, never raise it.** Anything the site's settings page can write, the site's own code can write too, so a ceiling the site could raise would be lifted by the hacked plugin it exists to slow. The site's own setting, `outbound_speed_ceiling_mbit` (Settings, Outbound transfer), counts only when it is lower than root's figure. On every run the unit reads it from the site as the web server's user (inside the container, or on the host for a bare-metal site) with `utils/outbound_site_ceiling.php`, and takes only a whole number from what comes back. On bare metal the lowest of the machine's sites holds them all, since they share one ceiling. Every run then tells each site its outcome in `/run/joinery/outbound_limits.site` (on, off, not in force, the ceiling refused, or not covered because the site is not on a network of its own) and the figures in force, and the settings page shows them. To go higher it shows the command to run on the server and what that risks. Where someone else hosts the site, it says to ask them.

The connection figures are not on the settings page. Real use never meets them; an owner who knows why changes them with the flags or `joinery-limits`.

On a machine its management node manages, the node page turns the limits on or off and sets the figures, the machine's or one container site's, through the host agent's `outbound_limits` word. A machine the management node creates is installed with the figures in its provisioning settings, and with `--outbound-set-by=plane`, so its sites' settings pages say the figures are set by whoever hosts them.

Every drop counts against the site that sent it. The host report carries each site's count, and the node page shows a site whose limits dropped anything since the last report in amber, because many dropped connections is how scanning shows. Counts start again from zero when the machine reboots.

## SSL Certificates

SSL is configured automatically when a domain (not localhost or an IP) is provided. The full decision tree, the vhost shape and renewal are in [Deploy and Upgrade § Apache Vhost](deploy_and_upgrade.md#apache-vhost).

### How it works

1. The installer writes the site's vhost from the template (`default_virtualhost.conf` for bare-metal, `default_proxy_vhost.conf` for a Docker site's proxy on the host). Its `:443` host answers from the first minute with a self-signed placeholder certificate.
2. It checks whether a request for the domain **reaches this box**, directly or through an edge such as Cloudflare. If it does, Certbot fetches a Let's Encrypt certificate for the domain (and `www` when that reaches here too) over HTTP-01. Certbot only issues; it never edits the vhost.
3. If the name does not reach here, or HTTP-01 fails, a DNS-01 challenge is tried when the domain's nameservers are a provider the installer knows (Cloudflare, Route 53, Linode, DigitalOcean) and that provider's credential file exists at `/etc/letsencrypt/<provider>.ini`.
4. If neither works, the install goes ahead anyway and no certificate is issued. The site serves HTTP: the HTTP→HTTPS redirect waits for the real certificate.

DNS not being ready never stops an install, and it does not leave you anything to remember either.

The same steps run for both modes. A Docker site's certificate lives on the host, where its reverse proxy terminates TLS.

#### The retry timer

An install that could not issue a certificate leaves behind a systemd timer, `joinery-ssl-retry@{domain}`, that finishes the job whenever the name reaches the box — minutes later or a week later. Nothing needs to be run by hand. `sysadmin_tools/setup_ssl.sh` arms the same timer whenever it ends with no CA-signed certificate in place, so a run that came too early, such as a site copy's switch-over running it seconds after the record moved, is followed up on its own.

Each run fetches a one-time value through the domain first and only invokes Certbot when that request landed here. That is what makes an open-ended retry safe: Let's Encrypt allows five *failed validations* per hostname per hour, and a probe that does not reach here costs nothing against that budget. On a CA-issued certificate the timer disables itself and removes its config.

```bash
sudo systemctl list-timers 'joinery-ssl-retry@*'      # is one pending
sudo journalctl -fu joinery-ssl-retry@<yourdomain.com>   # what it is seeing
```

Its state is a single file per domain at `/etc/joinery/ssl-retry/{domain}.conf`. Delete it to stop the retries. Each run also writes `/etc/joinery/ssl-retry/{domain}.status`, readable by the site: when it last looked, what it found (`not_reached`, `edge_strict`, `edge_no_site`, `requesting`, `failed`, `issued`), and on a failure the certificate authority's own reason, which sees the server from outside and so shows a firewall in front of it.

#### Why there is no certificate yet

Three views give the same findings (`setup_https_findings()` in `logic/setup_https_check_logic.php`): every address the name answers with that is not this server, a name that points at another server entirely, and the last certificate attempt's reason.

- **`/https-status`** on the site, over plain HTTP, with no sign-in: everything on it is public already (DNS, whether there is a certificate). Its diagnosis is reused for a minute, so it cannot be used to make the server repeat its outside lookups. The sign-in page links it while the server waits for a certificate, since a password typed there would travel unprotected.
- **The setup wizard's Secure connection step**, for the signed-in owner, with the `manage_domain.sh` command for this site when the name points elsewhere.
- **`sudo joinery-https-check [SITENAME]`** in the server's console (installed when the retry is armed), adding the exact commands and the retry's journal lines.

A check made from the server itself cannot see a firewall in front of it (the server reaches its own address without leaving the machine), which is why the certificate authority's reason is the one that matters there.

### Skip SSL

```bash
sudo ./install.sh site <sitename> <yourdomain.com> --no-ssl
```

What `--no-ssl` gives you: a site that answers on plain HTTP for its domain. No HTTP→HTTPS redirect exists until a Let's Encrypt certificate does: the redirect is gated on that certificate, so a visitor is never sent to the placeholder certificate their browser would warn about.

### Issuing by hand

To issue now rather than wait for the timer, or after adding a DNS provider credential file:

```bash
sudo /var/www/html/{sitename}/maintenance_scripts/sysadmin_tools/setup_ssl.sh <yourdomain.com>
```

It runs the same steps as the installer, for both modes, and leaves the site on HTTP if none succeeds.

## Cloudflare Proxy Support

A domain behind Cloudflare's proxy (orange cloud) gets an origin certificate the same way as one pointed straight at the box: the HTTP-01 challenge arrives through the edge. The installer says when it sees Cloudflare in front.

Set Cloudflare → SSL/TLS to **Full** (or Flexible), not Full (Strict), until the first certificate lands. Full (Strict) refuses the placeholder certificate, so the challenge cannot get through; the installer, the retry timer's journal and the node's health panel all say so when they see it. Once the Let's Encrypt certificate is in place, Full (Strict) works with no further step, and renewals keep working in any mode. No Cloudflare Origin Certificate is needed.

The challenge has to get past the edge: Under Attack mode, or a firewall rule that challenges every request, stops Let's Encrypt's validator there.

## Themes and Plugins

By default, fresh installs include only the core application. Use `--themes` to download stock themes and plugins from the upgrade server during site creation:

```bash
sudo ./install.sh site <sitename> <yourdomain.com> <port> --themes
```

Everything the installer downloads (the newest core for a container's image, themes, plugins) is unpacked beside the tree and goes into it only once its signature holds against the release keys the installer carries. A core that does not pass is named in the output and left out; the site is then built from the installer's own copy. A theme or plugin that does not pass, or cannot be fetched, ends the install: the output names it and says why, nothing of the site is in place yet, and the same command can be run again.

To download themes and plugins after the site exists, use `upgrade.php`:

```bash
# Docker
docker exec <sitename> php /var/www/html/<sitename>/public_html/utils/upgrade.php

# Bare-metal
php /var/www/html/<sitename>/public_html/utils/upgrade.php
```

The `--themes` flag uses the same distribution system as `upgrade.php`. See [Deploy and Upgrade](deploy_and_upgrade.md) for the upgrade pipeline.

## Domain Management

Use `manage_domain.sh` (in `maintenance_scripts/sysadmin_tools/`) to give a site a domain, change it, or take it away after the install. It works for container and bare-metal sites. For a bare-metal site, run the site's own copy (`/var/www/html/{site}/maintenance_scripts/sysadmin_tools/`). For a container site, run it on the host: from the host agent's tree (`/opt/joinery-agent/tree/maintenance_scripts/sysadmin_tools/`) when the host runs the agent, otherwise from the extracted release the site was installed from.

```bash
cd maintenance_scripts/sysadmin_tools

# Current state: domain, certificate, whether the retry timer is waiting
sudo ./manage_domain.sh status <sitename>

# Assign or change the domain, with a certificate
sudo ./manage_domain.sh set <sitename> <yourdomain.com>

# Without a certificate for now (it serves HTTP; setup_ssl.sh issues one later)
sudo ./manage_domain.sh set <sitename> <yourdomain.com> --no-ssl

# Remove the domain (the site answers at the machine's address, like an install with no domain)
sudo ./manage_domain.sh clear <sitename>

# Go ahead although the site holds passkeys (see below)
sudo ./manage_domain.sh set <sitename> <yourdomain.com> --confirm

# Put back the configuration from before the last set or clear
sudo ./manage_domain.sh rollback <sitename>
```

`set` does what the installer does for a domain:

- The site's vhost, `/etc/apache2/sites-available/{site}.conf`, is rendered from the same template (the host's reverse proxy for a container site, the site's own vhost on bare metal) and recorded as the converger's render, so later converges keep it current. A bare-metal vhost carrying hand edits is refused rather than overwritten.
- The certificate is issued as in [SSL Certificates](#ssl-certificates), through Cloudflare too. When none can be issued yet, the retry timer waits for the new name, and the old name's timer stops.
- The site's own address (`webDir`, in its config and its settings) changes to match.

**Passkeys belong to the domain they were made on.** Before `set` or `clear` changes anything on a site that holds passkeys, it asks the site what the move would stop (`domain_bound_credentials.php`, counts only, machine accounts left out) and stops, saying who is affected and what to do about it before the move, while the passkeys still work:

- People who use a passkey to sign in or to confirm it is them. Each makes a new one once signed in on the new domain.
- People with no authenticator app. After the move they sign in with their password alone and must add a new passkey or an authenticator app before anything else (see [Account Security](account_security.md#re-enrollment-after-a-domain-move)); setting up an authenticator app before the move spares them that.
- People who unlock sealed data with a passkey. They need a recovery code or passphrase instead; someone with a vault only passkeys unlock cannot open it after the move, so they make recovery codes first.

Run the same command again with `--confirm` to go ahead. A check that cannot run (the database unreachable) says why and needs `--confirm` too; a site on a release without the check gets a warning and moves. `rollback` prints the same and goes ahead. A site with no passkeys moves with no question. Only passkeys made for the current domain are counted: one left behind by an earlier move already counts nowhere (see Passkeys), and is shown on its owner's security page for removal.

A domain change also signs everyone out and forgets every trusted device, since both cookies belong to the old name. Anything outside the site that holds the old address, such as a sign-in provider's callback URL or a payment provider's webhook, is updated at that provider. Running `reconcile_site.sh --domain` directly, or restoring a backup onto a machine under another name, moves the passkeys as surely. There `reconcile_site.sh` prints the same effects as warnings and goes ahead (by then the restored data is in place), counted for the domain the site leaves: the backup's, or the one the site named before.

Every `set` and `clear` saves the files it replaces under `/var/lib/joinery/sites/{site}/domain_sets/`, a folder only root can open, and `rollback` restores from there alone. The site's own `backups/` folder belongs to the website, and what a rollback restores is read by Apache as root. For a container site, `set` also disables `000-default.conf`, so bare-IP requests reach the site rather than Ubuntu's welcome page. The old name's certificate stays on the machine; `remove_site_certificate.sh` removes it once nothing uses it.

## Site Management

### Docker container lifecycle

```bash
docker stop <sitename>
docker start <sitename>
docker restart <sitename>
docker ps --filter "name=<sitename>"
```

### Logs

```bash
# Docker
docker logs <sitename>                                       # Startup
docker logs -f <sitename>                                    # Follow
docker logs --tail 100 <sitename>                            # Last 100
docker exec <sitename> tail -100 /var/www/html/<sitename>/logs/error.log

# Bare-metal
tail -f /var/www/html/<sitename>/logs/error.log
tail -f /var/log/apache2/access.log
```

### Shell access

```bash
# Docker
docker exec -it <sitename> bash

# Bare-metal — just use the host shell
cd /var/www/html/<sitename>/
```

### Apache management

In Docker, **never `service apache2 restart`** — it kills the container. Use `reload` or `graceful`:

```bash
docker exec <sitename> service apache2 reload
docker exec <sitename> apache2ctl graceful
docker exec <sitename> apache2ctl configtest
```

Bare-metal:

```bash
sudo systemctl reload apache2
sudo apache2ctl configtest
```

### PostgreSQL access

A site's database answers only on its own machine. On a standalone server PostgreSQL listens on `localhost`, and `pg_hba.conf` admits local and loopback connections only. In a Docker site the container's PostgreSQL admits its own loopback and the Docker host, which reaches it through the site's database port published on the host's `127.0.0.1`; every other container on the host is refused. `host_housekeeping.sh` holds this on every converge and at every container start: any rule admitting another address is removed (the first rewrite keeps the original as `pg_hba.conf.pre-local-only`), and a standalone server's `listen_addresses` is pinned by `conf.d/99-joinery-local-only.conf`.

There is no exception. A machine that needs a site's data reads it through the site's API, over HTTPS, with a scoped machine key — as ScrollDaddy's DNS resolvers do (`plugins/dns_filtering/docs/overview.md`). A `config/postgres_access.conf` left on a config volume is not read; housekeeping names it in its output until it is removed.

```bash
# Docker
docker exec -it <sitename> psql -U postgres -d <sitename>

# Bare-metal (as root)
sudo psql -U postgres -d <sitename>
```

## Maintenance Operations

### Database backup and restore

```bash
# Backup (Docker)
docker exec <sitename> pg_dump -U postgres <sitename> | gzip > backup.sql.gz

# Backup (bare-metal)
./maintenance_scripts/sysadmin_tools/backup_database.sh <sitename>

# Restore (Docker)
docker cp backup.sql.gz <sitename>:/root/backup.sql.gz
docker exec -it <sitename> bash /var/www/html/<sitename>/maintenance_scripts/sysadmin_tools/restore_database.sh <sitename> /root/backup.sql.gz

# Restore (bare-metal)
./maintenance_scripts/sysadmin_tools/restore_database.sh <sitename> backup.sql.gz
```

Run `backup_database.sh` with no database name and it backs up every database on
the machine, except any that a site's config names as its `dbname_test`. A test
database holds no content of its own — it is rebuilt from live on demand — so
backing one up would ship a second encrypted copy of the site's data for
nothing. The skips are listed in the run's output. The match is exact and a
database that is some site's live `dbname` is never skipped, so a separate test
**site** (`{site}_test`, with real content of its own) is always backed up.

### Update application code

Both modes upgrade with `upgrade.php`, run where the site runs:

```bash
# Docker
docker exec <sitename> php /var/www/html/<sitename>/public_html/utils/upgrade.php

# Bare-metal
php /var/www/html/<sitename>/public_html/utils/upgrade.php
```

Re-creating a container does not change its code: the code lives in the site's own volumes, which the image fills only the first time. A container rebuild is for a change to the system underneath (a new base image), not for a release. For more detail on the upgrade pipeline and on rebuilds, see [Deploy and Upgrade](deploy_and_upgrade.md).

### Run database migrations

```bash
# Docker
docker exec <sitename> php /var/www/html/<sitename>/public_html/utils/update_database.php

# Bare-metal
php /var/www/html/<sitename>/public_html/utils/update_database.php
```

### Remove a site

`remove_account.sh` detects whether the site is Docker or bare-metal and handles both:

```bash
sudo ./maintenance_scripts/sysadmin_tools/remove_account.sh <sitename>
sudo ./maintenance_scripts/sysadmin_tools/remove_account.sh <sitename> -y   # No prompt
```

| Docker sites                                  | Bare-metal sites                                        |
|-----------------------------------------------|---------------------------------------------------------|
| Docker container                              | Website directories, and their mounts on the data root  |
| All Docker volumes (postgres, uploads, etc.)  | Its test site (`--with-test-site`): files, vhost, database |
| Docker image                                  | Apache VirtualHosts and their certificates              |
| The proxy VirtualHost on the host, and its certificates | The converger's records of those VirtualHosts |
| Build directory                               | PostgreSQL databases (the site's, its test site's, and the test suite's `test_<site>`) |
|                                               | The host converger, when it runs for this site          |
|                                               | Its scheduled-task cron entry, log rotation and mail-unlock service (its test site's too) |
|                                               | What its plugins installed on the machine, by each plugin's host remover (its test site's too) |

A site whose container is being replaced (`recreate_site.sh`) is not removed: the script says so and changes nothing; run it again when the replacement has finished.

On bare metal root signs in to PostgreSQL by peer, so the script never stops at a password prompt; open connections to the databases are ended first. The script holds the host converger's lock while it runs, so the converger cannot write anything of the site back. When the machine's host converger ran for this site, it goes too, and the machine's own converger (no site) is installed from the agent's support bundle when that is on the machine; otherwise the agent installs it once it starts with no site. The script ends by checking that everything is gone, PostgreSQL included, and prints `DECOMMISSION_VERIFIED` or names what is left.

The converger's records beside a VirtualHost (`.<site>.conf.rendered` and `.<site>.conf.refused`) go with it, for both kinds of site: a new site of the same name compared with another site's record reads as edited by hand and takes no template change.

## Troubleshooting

### Container won't start

```bash
docker logs <sitename>
```

Common causes: port already in use (the installer normally detects this and offers alternatives), volume permission issues, or out of disk space.

### Services not running after a host restart

The container's CMD should bring services up automatically. If not:

```bash
docker exec <sitename> service postgresql start
docker exec <sitename> service apache2 start
```

### Permission errors (bare-metal)

```bash
sudo ./fix_permissions.sh <sitename> --production
```

### Database load failure during install

Almost always a damaged or locally modified `joinery-install.sql.gz`. The file is read whole before a database is made, and loaded in one transaction as the site's own database user. The install says what was wrong with it, leaves no half-made database behind, and can be run again.

1. Verify any locally-modified `joinery-install.sql.gz` for SQL syntax.
2. Confirm UTF-8 encoding on the SQL file.

`pg_hba.conf` settings, authentication method, and database user permissions are not the cause — the installer handles all of those.

Debugging:

```bash
docker logs <sitename> 2>&1 | grep -i "error\|fail"

docker exec -it <sitename> bash
su postgres -c "psql -d <sitename> -c '\\dt'"
```

### Composer autoload errors after cloning

The `composerAutoLoad` setting was copied from the source and points to an invalid absolute path. Set it back to the portable relative path:

```bash
# Docker
docker exec -it <sitename> bash
PGPASSWORD='your_db_password' psql -U postgres -d <sitename> \
  -c "UPDATE stg_settings SET stg_value = '../vendor/' WHERE stg_name = 'composerAutoLoad';"

# Bare-metal
sudo -u postgres psql -d <sitename> \
  -c "UPDATE stg_settings SET stg_value = '../vendor/' WHERE stg_name = 'composerAutoLoad';"
```

### Port conflict handling

If the chosen port is in use, the installer shows existing Joinery containers and suggests the next available port pair, then prompts you to accept.

## Script Reference

### `install.sh`

| Subcommand                | Purpose                                       |
|---------------------------|-----------------------------------------------|
| `install.sh docker`       | Install Docker (one-time)                     |
| `install.sh server`       | Set up bare-metal host (one-time)             |
| `install.sh site …`       | Create a new Joinery site                     |
| `install.sh list`         | List existing sites                           |
| `install.sh build-base [--fresh]` | Build the base image; `--fresh` pulls Ubuntu's image again and uses no cached layer |

Global flags:

| Flag         | Description                                                |
|--------------|------------------------------------------------------------|
| `-y`, `--yes`   | Auto-accept all prompts (non-interactive)               |
| `-q`, `--quiet` | Suppress progress output; show errors and final summary |

`install.sh site` options:

```
install.sh [-y] [-q] site [--docker|--bare-metal] SITENAME [DOMAIN] [PORT] [OPTIONS]

  --activate THEME       Activate this theme after install
  --with-test-site       Create a companion test site (bare-metal only)
  --themes               Download stock themes/plugins from upgrade server
  --no-ssl               Skip automatic SSL setup
  --dormant --copy-of=ID --copy-of-key=KEY
                         The target of a site copy: bare metal, alone on the machine,
                         no certificate attempt, quiet once installed (see below)
```

`--dormant --copy-of=ID --copy-of-key=KEY` installs the target of a site copy (`specs/site_copy.md`): the site that will be replaced whole by node `ID`'s backups. `KEY` is node `ID`'s agent public key (base64), by which the copy checks every export its source signs. It installs as any bare-metal site does, makes no certificate attempt (the source's certificate travels with the copy), and ends in the quiet state `quiet copy` ([Deploy and Upgrade](deploy_and_upgrade.md), *The quiet state*), with the source's node id and key recorded beside it. The three flags go together. A copy is installed from the source's own release (`utils/latest_release?version=X.Y.Z`), because `vendor/` never travels in a backup; the source's **Copy** tab on its management node shows the whole command. It refuses on a machine that hosts any other site or runs Docker containers, because the quiet state quiets the whole machine, and with `--with-test-site`, `--docker` or a port.

### Supporting scripts

| Script                          | Purpose                                                        | Called by                              |
|---------------------------------|----------------------------------------------------------------|----------------------------------------|
| `_site_init.sh`                 | Internal site initialization (DB, config, Composer)             | `install.sh site`, Dockerfile CMD      |
| `fix_permissions.sh`            | Sets ownership and permissions on site files                    | `_site_init.sh`, manual                |
| `Dockerfile.template`           | Template for building Docker images                             | `install.sh site` (Docker), `recreate_site.sh` |
| `site_refresh.sh`               | Nightly check for Ubuntu fixes; replaces the sites' containers  | `joinery-site-refresh.timer`           |
| `default_Globalvars_site.php`   | Template for site configuration                                 | `_site_init.sh`                        |
| `default_virtualhost.conf`      | Template for Apache VirtualHost                                 | `_site_init.sh`                        |

`_site_init.sh` is internal — don't invoke it directly. Use `install.sh site`.

### Sysadmin tools

Located in `maintenance_scripts/sysadmin_tools/`:

| Script                  | Purpose                                                  |
|-------------------------|----------------------------------------------------------|
| `manage_domain.sh`      | Domain management: `set`, `clear`, `status`, `rollback` |
| `backup_database.sh`    | Backup PostgreSQL database                               |
| `restore_database.sh`   | Restore PostgreSQL database                              |
| `backup_project.sh`     | Full site backup (files + database)                      |
| `restore_project.sh`    | Restore a site's data (`--with-code`: its code too)      |
| `finish_restore.sh`     | Finish a restore that could not bring the site up        |
| `copy_database.sh`      | Copy database between sites                              |
| `remove_account.sh`     | Remove a site completely                                 |
| `recreate_site.sh`      | Replace a site's container on the current base image     |
| `security_check.sh`     | Hourly: the security fixes this machine is waiting for   |

### Reverse proxy for production (multiple Docker sites on 80/443)

Several Docker sites share ports 80 and 443 through Apache on the host, which `install.sh site` installs and configures: each site with a domain gets `/etc/apache2/sites-available/{site}.conf`, rendered from `default_proxy_vhost.conf`, forwarding to the container's port on `127.0.0.1`. The proxy names the visitor in `X-Forwarded-For` and the container takes the real client from it (see [Deploy and Upgrade § Two-tier Apache](deploy_and_upgrade.md#two-tier-apache-real-client-ip)). The certificate is issued as described under [SSL Certificates](#ssl-certificates). Write no vhost of your own for a site: the installer's carries the forwarding, the placeholder certificate and the `www` redirect that a hand-written one misses.

## Related Documentation

- [Deploy and Upgrade](deploy_and_upgrade.md) — Upgrade pipeline and `upgrade.php`
- [Publish/Upgrade System Analysis](publish_upgrade_system_analysis.md) — How upgrade archives are built and distributed
- [Server Manager](/plugins/server_manager/docs/overview.md) — Remote node management and applying upgrades via the admin UI
- [Settings](settings.md) — Configuring a site after installation
