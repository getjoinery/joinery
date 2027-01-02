<?php
/**
 * SupportBundlePublisher — the signed script tree a machine with no Joinery
 * site runs its primitives from (specs/agent_machine_posture_and_relay_converge.md §4).
 *
 * WHAT PROBLEM THIS SOLVES, in one sentence: a machine the plane manages but
 * that hosts no site — a mail relay, a Docker host — has no release tree, so it
 * has nothing to verify a script against, so it cannot run one at all.
 *
 * The agent will not execute a script as root that it cannot prove the
 * publisher shipped. On a node that proof is the site's own signed
 * RELEASE_MANIFEST. A siteless machine has no site, no manifest and therefore
 * no script primitives whatsoever — its entire vocabulary is embedded Go. That
 * is the constraint that made "rewrite the relay provisioning in Go" look
 * necessary, and it is a constraint about verification rather than about
 * language: what a relay needs is not Go instead of a script, it is a script it
 * can prove.
 *
 * So this ships one: a small tarball carrying exactly the scripts those
 * machines invoke, plus its own RELEASE_MANIFEST and .sig signed with the same
 * release key everything else is. The agent fetches it over the channel,
 * verifies the signature against the key compiled into its binary, unpacks it
 * root-owned, and resolves script primitives against it.
 *
 * THE PLANE IS NOT A TRUST ROOT HERE AND THIS FILE IS WHY THAT IS TRUE. The
 * signing happens at publish time with the release key; the plane that later
 * SERVES these bytes over the agent channel signs nothing and vouches for
 * nothing. A compromised plane can withhold a bundle or serve an old one. It
 * cannot serve one the fleet will run.
 *
 * PATHS ARE SITE-ROOT-RELATIVE inside the bundle, exactly as they are in a
 * release manifest. That is what lets one primitive declare one ScriptPath and
 * have it resolve correctly whether the machine running it has a site tree or a
 * bundle — the posture stops being something a primitive has to know about.
 *
 * THE VERSION IS A CONTENT HASH, not the release number. A publish that changes
 * no bundled script must produce a byte-identical bundle, the same way an
 * unchanged agent leaves agent_dist alone — otherwise every publish hands every
 * siteless machine a download whose only difference is a version string. The
 * hash of the manifest body answers "has the content changed" directly, with
 * nothing to keep in step.
 *
 * @version 1.56 - carries the DNS server's installer and updater (HOST_PLUGIN_INSTALLERS,
 *                 specs/dns_servers_update_themselves.md WP3)
 * @version 1.55 - carries _site_supervisor.sh, which a site's image holds a copy of
 * @version 1.54 - carries _site_db.sh, which install_package_fixes.sh names
 * @version 1.53 - carries multi_tenant_host.sh, whose refresh host_housekeeping.sh runs on a multi-tenant host
 * @version 1.52 - carries render_vhost.sh and the proxy templates: a container host keeps its sites' proxy vhosts current
 * @version 1.51 - carries php_sandbox.sh, the script of the two PHP fence words of agent 1.155.0
 * @version 1.50 - carries top_processes.sh, the machine word of agent 1.153.0
 * @version 1.49 - carries kernel_module.sh, the machine word of agent 1.152.0
 * @version 1.48 - the bundle no longer carries disable_root_login.sh (specs/remove_emergency_root_access.md)
 * @version 1.47 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 1.46 - carries _config_value.php, which host_housekeeping.sh section 4c and install_package_fixes.sh name
 * @version 1.45 - carries unjoined_refresh.sh and install_agent.sh (specs/security_fixes_on_relay_and_dns.md WP4, WP5)
 * @version 1.44 - carries _pg_admin.sh, which host_housekeeping.sh sources (specs/postgres_superuser_peer_auth.md)
 * @version 1.43 - carries quiet_check.sh, the machine word of agent 1.133.0 (specs/automatic_reboot_when_quiet.md)
 * @version 1.42 - carries unban_address.sh, the machine word of agent 1.131.0 that lifts one fail2ban ban
 * @version 1.41 - carries install_package_fixes.sh and fixes/ACTIVE, so a container host fetches the package
 *                fixes its base installs (specs/package_fixes_ahead_of_ubuntu.md WP3)
 * @version 1.40 - staged in a private temporary folder: in the site tree the converger changed a copy's mode
 *                mid-tar and the build failed with 'file changed as we read it'
 * @version 1.39 - a bundle whose files are unchanged is built again when another key signed it (a key
 *                rotation's step 4): bundledSignature() (release_key_rotation rehearsal B4)
 * @version 1.38 - carries never_do_check.sh, the machine word of agent 1.106.0 (the never-do list)
 * @version 1.37 - carries site_converger.sh, the machine word of agent 1.98.0 that reads whether a site
 *                container's converger is running
 * @version 1.36 - carries _host_restrictions.sh, which host_housekeeping.sh reads before it treats a tree that
 *                is not root's as a developer's box
 * @version 1.35 - carries disable_root_login.sh, the machine word of agent 1.95.0 that turns root SSH login off
 *                 (specs/implemented/beta_break_glass_root_access.md 5.3)
 * @version 1.34 - carries arm_ssl_retry.sh: setup_ssl.sh run from the bundle armed no certificate retry,
 *                so a container host's site whose name did not reach it yet never got a certificate (B109)
 * @version 1.33 - carries net_health.sh and web_workers.sh, the two machine words of agent 1.93.0
 *                (specs/slow_request_diagnosis_words.md)
 * @version 1.32 - carries site_certificate_stage.sh, a site container's certificate staged for its copy's export
 *                 (specs/site_copy_anything_to_anything.md D4)
 * @version 1.31 - a leftover partial bundle is removed only when there is one (an unlink of none left a
 *                warning that a test's crash report named as its cause)
 * @version 1.30 - carries security_check.sh, the hourly look for security fixes, which host housekeeping installs on
 *                 a Docker host too (fleet_security_patching WP1)
 * @version 1.29 - carries install_security_updates.sh: Install security updates now works on a Docker host
 * @version 1.28 - carries copy_probes.sh, the copy_probes word on a host whose site containers a copy's security
 *                 check probes (specs/site_copy_final_test.md, the rig)
 * @version 1.27 - carries host_runner_lock.sh, which remove_account.sh and install.sh source to hold the host
 *                 converger off a site they change: without it a bundle-run removal went unheld (B3); and
 *                 trust_forwarder.sh, the trust_forwarder word on a host fronting a copy in a container
 * @version 1.26 - carries site_refresh.sh and recreate_site.sh, the nightly and on-the-word replacement of a
 *                 site container (specs/multi_tenant_host_hardening.md D9), and what they build from: both
 *                 Dockerfiles, the site start command and the vhost template
 * @version 1.25 - carries _kernel_settings.sh, the pinned kernel and network settings host_housekeeping.sh
 *                 writes and host_report.sh reports on (specs/multi_tenant_host_hardening.md WP1)
 * @version 1.24 - carries install_site_engine.sh and the five site_engine/ files it reads (ENGINE and the site
 *                system call filter with their records): host housekeeping converges an engine host onto its
 *                release's engine and filter, which only install.sh did before (specs/site_container_engine.md B32)
 * @version 1.23 - carries site_quiet_host.sh, the host's half of a site container's quiet state (the
 *                site_quiet_host word, host housekeeping, the engine's hook), and discard_copy.sh, a dormant
 *                copy removed from its host (specs/site_container_engine.md D9)
 * @version 1.22 - carries listening_sockets.sh, container_inventory.sh and reboot_machine.sh: the three machine words of
 *                 agent 1.76.0 work on a siteless host
 * @version 1.21 - carries _site_engine.sh, which install.sh and _site_run_spec.sh source to name the engine a
 *                 host's sites run on: without it a site container engine host's reach probe (setup_ssl.sh)
 *                 called Docker, which is not there, and no certificate was ever issued (B11)
 * @version 1.20 - carries host_swap.sh, the host installer that keeps a machine's swap in compressed memory (B32)
 * @version 1.19 - carries the mail gateway's installer and binaries: a Docker host runs it --machine for its
 *                 container sites (HOST_PLUGIN_INSTALLERS, specs/mail_apps_plugin.md § A4)
 * @version 1.18 - publish() takes $source_root: the scripts are copied from the release's build
 *                 directory (the commit, ReleaseCommit::exportTree()), not the working tree
 * @version 1.17 - carries joinery_data_root.sh and _docker_daemon_json.sh: the host converger's data-root
 *                 gate and growth tick, and the disk pool's check, which reads the data root
 *                 (one_data_root WP1)
 * @version 1.16 - the tarball is deterministic (sorted, epoch mtimes, no owner, normalised modes,
 *                 gzip -n): one staging tree is one byte string (spec release_transparency D2)
 * @version 1.15 - carries site_limits.sh and docker_disk_pool.sh: the site_limits word, which changes a
 *                 site's memory, CPU ceiling and disk allowance on its host (multi_tenant_docker_hosts WP6)
 * @version 1.14 - carries outbound_limits.sh and _site_run_spec.sh: the outbound_limits word, and host
 *                 housekeeping's refresh of the installed joinery-limits (node_outbound_and_transfer WP5)
 * @version 1.13 - carries suspended_page.sh: the suspended_page word, which shows a site's suspended page on
 *                 its host's proxy; and proxy_default_site.sh with _placeholder_cert.sh, which
 *                 host_housekeeping.sh runs on a host whose proxy has the default site
 * @version 1.12 - carries hold_container.sh: the hold_container word, which keeps a switch-over's old container
 *                 stopped
 * @version 1.11 - carries remove_site_certificate.sh: the remove_site_certificate word, and remove_account.sh
 *                calls it as its sibling for the removed site's certificates
 * @version 1.10 - carries rspamd_stateless.sh, which provision_relay.sh sources
 * @version 1.9 - carries reclaim_managed_file.sh and _host_files.sh (host_housekeeping.sh sources it)
 * @version 1.8 - carries restart_unit.sh and restart_container.sh: the repairs of service_health and
 *                container_health, and the Restart buttons, work on a Docker host
 * @version 1.7 - carries reset_failed_unit.sh: the Clear beside a failed unit works on a siteless host
 *                as the Why? beside it does
 * @version 1.6 - carries unit_journal.sh and disk_usage.sh: the two observe words of
 *                specs/disk_headroom_and_unit_diagnosis.md answer about a machine, and a siteless
 *                host has units and a disk like any other
 * @version 1.5 - carries the host runner and the host installers (specs/agent_tier1_recipes.md item 6b):
 *                _plugin_installers_start.sh, _tree_trust.sh, host_housekeeping.sh,
 *                install_host_converger.sh and the Cloudflare range list housekeeping reads, so a
 *                machine with no site converges its own fail2ban and installs its own host timer
 *                through host_converge (the runner's --machine mode), and is not only reported on
 * @version 1.4 - carries host_report.sh: the host_report observe word names it, and a siteless
 *                machine (the Docker host) answers the Host card out of its bundle like any node
 * @version 1.3 - carries the relay build: provision_relay.sh and the prebuilt sealer binaries
 *                (specs/relay_without_a_shell.md); the publish builds the sealer first
 * @version 1.2 - a site that may not sign tree manifests (TreeManifestPublisher::authority) does not
 *                rebuild the bundle; the one received from upstream carries forward
 * @version 1.1 - first live consumer: the Docker host's decommission_site runs the bundled
 *                remove_account.sh, so hasConsumer() is true and the publish pipeline builds
 *                the bundle
 */

class SupportBundlePublisher {

	/**
	 * Whether any machine in the fleet consumes a support bundle.
	 *
	 * TRUE since the Docker host became a paired machine-posture node (owner,
	 * 2026-08-31, specs/docker_host_agent.md): it runs decommission_site from
	 * the bundle-supplied remove_account.sh, and later gains certificate work
	 * (setup_ssl.sh) and container install through the same door.
	 */
	public static function hasConsumer() {
		return true;
	}

	/** Where the bundle ships. Beside the agent artifact, served by the same endpoint. */
	const BUNDLE_NAME = 'support_bundle.tar.gz';
	const INFO_NAME   = 'support_bundle.json';

	/**
	 * What a siteless machine's primitives invoke. Site-root-relative paths,
	 * and a DELIBERATE LIST rather than a directory sweep.
	 *
	 * A sweep would be shorter and would quietly widen the set of things a
	 * relay can be asked to execute every time somebody adds a file to
	 * sysadmin_tools. Every entry here is a script some primitive actually
	 * names; adding one is a decision, and a reviewer sees it.
	 *
	 * Ordering note for whoever adds the next one: a script that SOURCES
	 * another (setup_ssl.sh sources install.sh from a sibling directory) needs
	 * that sibling here too, at the same relative path. The layout inside the
	 * bundle is the layout the scripts expect to find themselves in.
	 *
	 * Two consumers. The Docker host: decommission_site runs remove_account.sh,
	 * and setup_ssl.sh waits for the certificate round. And the RELAY
	 * (specs/relay_without_a_shell.md): a relay runs no agent and invokes no
	 * primitive, but it is born from this bundle - its first-boot script fetches
	 * the bundle from the plane, checks the sha256 the plane put in the
	 * user-data, and runs provision_relay.sh out of it with the prebuilt sealer
	 * beside it. The relay does not verify the signature (it has no compiled-in
	 * key); for the relay the plane IS the trust root, and the spec says so.
	 *
	 * The sealer binaries are built by RelaySealerPublisher, which the publish
	 * pipeline runs BEFORE this publisher so the bundle carries the binaries
	 * that match this release's sealer source.
	 */
	private static $contents = array(
		'maintenance_scripts/sysadmin_tools/setup_ssl.sh',
		// setup_ssl.sh sources this for provision_origin_cert() and its
		// helpers; without it the bundle ships a script that cannot run.
		'maintenance_scripts/install_tools/install.sh',
		// setup_ssl.sh ends with no certificate when the name does not reach
		// this machine yet (a copy's switch asks seconds after the address
		// moves), and install.sh runs this, beside it, to arm the timer that
		// asks again. Without it the certificate is never retried. Sources
		// nothing; the timer it writes sources install.sh beside setup_ssl.sh.
		'maintenance_scripts/sysadmin_tools/arm_ssl_retry.sh',
		// install.sh and _site_run_spec.sh source this for the engine a host's
		// sites run on (Docker, or the site container engine) and call every
		// container command through it. Sources nothing.
		'maintenance_scripts/install_tools/_site_engine.sh',
		// decommission_site (self-verifying). Sources the next file.
		'maintenance_scripts/sysadmin_tools/remove_account.sh',
		// remove_account.sh and install.sh hold the host converger's lock
		// through this while they change a site (B3: a converger run during a
		// removal wrote the removed site's cache back). Sources nothing.
		'maintenance_scripts/sysadmin_tools/host_runner_lock.sh',
		// trust_forwarder: the host whose Apache fronts a copy in a container
		// believes the site's old server's X-Forwarded-For while its DNS moves
		// (specs/site_copy_anything_to_anything.md D1). Sources nothing.
		'maintenance_scripts/sysadmin_tools/trust_forwarder.sh',
		// copy_probes: a site container's walls proven by acting as the site,
		// for a copy's security check (specs/site_copy_final_test.md, the
		// rig). Sources nothing.
		'maintenance_scripts/sysadmin_tools/copy_probes.sh',
		// remove_site_certificate, and what remove_account.sh runs as its
		// sibling for each certificate the removed site's vhost named.
		// Sources nothing.
		'maintenance_scripts/sysadmin_tools/remove_site_certificate.sh',
		// host_report (sources nothing, reads nothing from its caller): the
		// machine as one bounded object, which a Docker host has as much as
		// a site does.
		'maintenance_scripts/sysadmin_tools/host_report.sh',
		// unit_journal and disk_usage, for the same reason as host_report: a
		// Docker host has failing units and a filling disk as much as a site
		// does, and both scripts source nothing and read nothing from their
		// caller. Without them here, a siteless machine refuses both words
		// with "its support bundle does not carry" — which is the correct
		// refusal for a script nobody shipped, and the wrong answer for a
		// question the host can perfectly well answer.
		'maintenance_scripts/sysadmin_tools/unit_journal.sh',
		'maintenance_scripts/sysadmin_tools/disk_usage.sh',
		// reset_failed_unit: unit_journal's counterpart, same list, sources
		// nothing. A unit a host can be asked about is one it can clear.
		'maintenance_scripts/sysadmin_tools/reset_failed_unit.sh',
		// listening_sockets, container_inventory and reboot_machine (agent
		// 1.76.0): what a Docker host listens on, every container on it, and
		// its reboot, each a machine's question. All three source nothing.
		'maintenance_scripts/sysadmin_tools/listening_sockets.sh',
		'maintenance_scripts/sysadmin_tools/container_inventory.sh',
		'maintenance_scripts/sysadmin_tools/reboot_machine.sh',
		// never_do_check (agent 1.106.0): the never-do list is the machine's,
		// asked of every host every five minutes. Sources nothing.
		'maintenance_scripts/sysadmin_tools/never_do_check.sh',
		// net_health and web_workers (agent 1.93.0): whether a Docker host
		// drops packets or connections, and its web tier's workers (none of
		// its own: the word says so). Both source nothing.
		'maintenance_scripts/sysadmin_tools/net_health.sh',
		'maintenance_scripts/sysadmin_tools/web_workers.sh',
		// quiet_check (agent 1.133.0): whether anyone is busy on a Docker host,
		// before the Reboot When Quiet task reboots it. Sources nothing.
		'maintenance_scripts/sysadmin_tools/quiet_check.sh',
		// kernel_module (agent 1.152.0): whether one named kernel module is
		// loaded on the machine and what holds it. Sources nothing.
		'maintenance_scripts/sysadmin_tools/kernel_module.sh',
		// top_processes (agent 1.153.0): what is using the machine's processor
		// and memory, and what its kernel killed for memory. Sources nothing.
		'maintenance_scripts/sysadmin_tools/top_processes.sh',
		// host_housekeeping.sh runs its refresh, which keeps a multi-tenant
		// host's walls and update settings at this release's. Reads
		// _kernel_settings.sh beside it, for its check only.
		'maintenance_scripts/install_tools/multi_tenant_host.sh',
		// php_sandbox_status (agent 1.155.0): the state of the PHP fence.
		// Reads only, and sources nothing.
		'maintenance_scripts/sysadmin_tools/php_sandbox.sh',
		// install_security_updates (agent 1.87.0): a Docker host needs its
		// fixes the day they ship as much as a site does. Sources nothing.
		'maintenance_scripts/sysadmin_tools/install_security_updates.sh',
		// The hourly look for security fixes (fleet_security_patching WP1):
		// host_housekeeping.sh installs its timer on every machine, a Docker
		// host included; it runs site_refresh.sh check there (listed below).
		'maintenance_scripts/sysadmin_tools/security_check.sh',
		// An unjoined machine's daily look for a newer release
		// (specs/security_fixes_on_relay_and_dns.md WP5): host_housekeeping.sh
		// installs its timer where the agent never joined. Sources nothing.
		'maintenance_scripts/sysadmin_tools/unjoined_refresh.sh',
		// The agent's installer, which the relay's first boot runs out of the
		// bundle on the agent artifact the plane hands it by pinned hash
		// (WP4). Sources nothing.
		'maintenance_scripts/install_tools/install_agent.sh',
		// restart_unit and restart_container: the repairs of service_health
		// and container_health. A Docker host runs its site containers and its
		// own fail2ban and cron; both scripts source nothing.
		'maintenance_scripts/sysadmin_tools/restart_unit.sh',
		// unban_address: one fail2ban ban lifted. A Docker host runs fail2ban
		// too; the script sources nothing.
		'maintenance_scripts/sysadmin_tools/unban_address.sh',
		'maintenance_scripts/sysadmin_tools/restart_container.sh',
		'maintenance_scripts/sysadmin_tools/hold_container.sh',
		// site_converger (agent 1.98.0): whether a site container's converger is
		// running, read from its host. Sources _site_engine.sh, as hold_container does.
		'maintenance_scripts/sysadmin_tools/site_converger.sh',
		// The site container engine and the filter every site runs under:
		// host_housekeeping.sh runs install_site_engine.sh converge on a host
		// that has the engine, which installs ENGINE's engine when it is not
		// the current one and writes the filter from the profile and its
		// records (each checked against the other). Sources nothing.
		'maintenance_scripts/install_tools/install_site_engine.sh',
		'maintenance_scripts/install_tools/site_engine/ENGINE',
		'maintenance_scripts/install_tools/site_engine/site_seccomp.json',
		'maintenance_scripts/install_tools/site_engine/site_seccomp.source',
		'maintenance_scripts/install_tools/site_engine/joinery_site_seccomp.json',
		'maintenance_scripts/install_tools/site_engine/joinery_site_seccomp.source',
		// Package fixes ahead of Ubuntu (specs/package_fixes_ahead_of_ubuntu.md
		// WP3, WP4): host_housekeeping.sh runs install_package_fixes.sh
		// converge on every machine; a container host fetches the fixes its
		// base installs and builds the base with them. ACTIVE is the signed
		// record of what to fetch. Sources nothing.
		'maintenance_scripts/install_tools/install_package_fixes.sh',
		'maintenance_scripts/install_tools/fixes/ACTIVE',
		// The site containers replaced when Ubuntu ships a fix
		// (specs/multi_tenant_host_hardening.md D9): site_refresh.sh, run by
		// the timer host_housekeeping.sh installs on a container host, builds the
		// base from install.sh and Dockerfile.base; recreate_site.sh, run by
		// it and by the recreate_site word, builds a site's image from
		// Dockerfile.template, the start command, the supervisor, the converger's
		// runner (listed with the host installers) and the vhost template. Both
		// source install.sh and the run spec helper (listed here).
		'maintenance_scripts/install_tools/site_refresh.sh',
		'maintenance_scripts/sysadmin_tools/recreate_site.sh',
		'maintenance_scripts/install_tools/Dockerfile.base',
		'maintenance_scripts/install_tools/Dockerfile.template',
		'maintenance_scripts/install_tools/_site_start.sh',
		'maintenance_scripts/install_tools/_site_supervisor.sh',
		'maintenance_scripts/install_tools/default_virtualhost.conf',
		// site_quiet_host: the host's half of a site container's quiet state
		// (specs/site_container_engine.md D9), run by the word of that name,
		// by host_housekeeping.sh (install and assert) and, as its installed
		// copy, by the site container engine's hook. Sources _site_engine.sh.
		'maintenance_scripts/sysadmin_tools/site_quiet_host.sh',
		// site_certificate_stage: a site container's own certificate lineage
		// staged inside it for its copy's export, and cleared after. Sources
		// _site_engine.sh, as site_quiet_host does.
		'maintenance_scripts/sysadmin_tools/site_certificate_stage.sh',
		// discard_copy: a dormant copy removed from its host, only while the
		// host records it as a copy. Runs remove_account.sh beside it.
		'maintenance_scripts/sysadmin_tools/discard_copy.sh',
		// suspended_page: a site's suspended page on the host's proxy. Sources
		// nothing.
		'maintenance_scripts/sysadmin_tools/suspended_page.sh',
		// site_limits: a site's memory, CPU ceiling and disk allowance changed
		// without a rebuild. Sources the run spec helper (below), and runs the
		// disk pool's script for the allowance.
		'maintenance_scripts/sysadmin_tools/site_limits.sh',
		'maintenance_scripts/install_tools/docker_disk_pool.sh',
		// The disk pool is the host's data root: docker_disk_pool.sh asks
		// joinery_data_root.sh whether it is mounted and reads daemon.json
		// through the helper. The runner, in --machine mode too, refuses to
		// run installers while a declared data root is not mounted, and grows
		// it as it fills (joinery_data_root.sh tick).
		'maintenance_scripts/install_tools/joinery_data_root.sh',
		'maintenance_scripts/install_tools/_docker_daemon_json.sh',
		// outbound_limits: the word that sets a host's outbound figures, and
		// what host_housekeeping.sh refreshes the installed joinery-limits from.
		// It sources the run spec helper beside it to write a site's own
		// figures, and install copies the helper beside the installed script.
		'maintenance_scripts/install_tools/outbound_limits.sh',
		'maintenance_scripts/install_tools/_site_run_spec.sh',
		// reclaim_managed_file on a host: moves a host file aside and runs the
		// bundled runner --machine --only=host_housekeeping.sh, which reads
		// _host_files.sh for the files it writes when absent.
		'maintenance_scripts/sysadmin_tools/reclaim_managed_file.sh',
		'maintenance_scripts/install_tools/_host_files.sh',
		// host_converge on a machine with no site: the runner in --machine
		// mode, rooted at this bundle, runs the two host installers. The
		// runner sources _tree_trust.sh (refusing to run anything as root
		// without it); host_housekeeping.sh reads the Cloudflare range list
		// at its site-root-relative path for the remoteip half; the timer
		// installer copies the runner to /usr/local/sbin and writes the
		// machine's unit. Nothing else from install_tools: a site installer
		// in this bundle would be a site installer on a machine with no site.
		'maintenance_scripts/install_tools/_plugin_installers_start.sh',
		'maintenance_scripts/install_tools/_tree_trust.sh',
		'maintenance_scripts/install_tools/host_housekeeping.sh',
		// host_housekeeping.sh asks whether the host refuses unsigned code
		// before it treats a tree that is not root's as a developer's box. A
		// machine with no restrictions record answers off, quietly.
		'maintenance_scripts/install_tools/_host_restrictions.sh',
		// host_housekeeping.sh sources it for root's peer sign-in to PostgreSQL;
		// a machine with no PostgreSQL never calls it.
		'maintenance_scripts/install_tools/_pg_admin.sh',
		// host_housekeeping.sh reads a site's domain with it (section 4c, a
		// server still named localhost) and install_package_fixes.sh a site's
		// settings, through _site_db.sh; a machine with no site never reaches
		// either call.
		'maintenance_scripts/install_tools/_config_value.php',
		'maintenance_scripts/install_tools/_site_db.sh',
		// The kernel and network settings every machine pins, one list:
		// host_housekeeping.sh writes them and host_report.sh reports
		// whether the kernel holds them (hardening). Sources nothing.
		'maintenance_scripts/install_tools/_kernel_settings.sh',
		// The machine's swap: compressed memory, never a disk (B32).
		'maintenance_scripts/install_tools/host_swap.sh',
		// The proxy vhosts of the machine's container sites: the renderer, the
		// render it shares with the installer, the template, and every proxy
		// template shipped before it, which is how it knows an old vhost is ours.
		'maintenance_scripts/install_tools/render_vhost.sh',
		'maintenance_scripts/install_tools/_vhost_render.sh',
		'maintenance_scripts/install_tools/default_proxy_vhost.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.00.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.01-308.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.01.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.02.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.03.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.03a.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.04.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.05.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.06.conf',
		'maintenance_scripts/install_tools/vhost_history/default_proxy_vhost-1.07.conf',
		'maintenance_scripts/install_tools/install_host_converger.sh',
		'public_html/includes/cloudflare_ip_ranges.txt',
		// host_housekeeping.sh runs proxy_default_site.sh install on a
		// multi-tenant host whose proxy has the default site, and that sources
		// _placeholder_cert.sh for the default site's certificate.
		'maintenance_scripts/install_tools/proxy_default_site.sh',
		'maintenance_scripts/install_tools/_placeholder_cert.sh',
		// The relay build, and the sealer it installs - one binary per
		// `uname -m` name, which is how provision_relay.sh finds its own.
		'public_html/plugins/mailbox/provisioning/provision_relay.sh',
		// The one rspamd configuration, which provision_relay.sh sources.
		'public_html/plugins/mailbox/provisioning/rspamd_stateless.sh',
		'public_html/plugins/mailbox/provisioning/bin/relay-sealer-x86_64',
		'public_html/plugins/mailbox/provisioning/bin/relay-sealer-aarch64',
		// The mail gateway on a Docker host: the runner's HOST_PLUGIN_INSTALLERS
		// runs this installer --machine, which installs the gateway switched off
		// and the timer that serves each container site that asks for mail apps
		// (specs/mail_apps_plugin.md § A4). Its binaries are built by
		// MailGatewayPublisher, which publish runs before this publisher.
		'public_html/plugins/mail_apps/provisioning/install_mail_gateway.sh',
		'public_html/plugins/mail_apps/provisioning/bin/mail-gateway-x86_64',
		'public_html/plugins/mail_apps/provisioning/bin/mail-gateway-aarch64',
		// A DNS server: the runner's HOST_PLUGIN_INSTALLERS runs the installer
		// --machine, which keeps the update timer in place, and the timer runs
		// the updater from here. The two programs are not carried: every machine
		// would take 64 MB for the few that run them. The updater fetches the
		// signed dns_filtering package instead
		// (specs/dns_servers_update_themselves.md WP3). The two examples are
		// what the installer's setup writes a new server's settings from.
		'public_html/plugins/dns_filtering/provisioning/install_dns_server.sh',
		'public_html/plugins/dns_filtering/provisioning/dns_server_update.sh',
		'public_html/plugins/dns_filtering/provisioning/scrolldaddy.env.example',
		'public_html/plugins/dns_filtering/provisioning/dns.json.example',
	);

	/**
	 * Build (or leave alone) the support bundle in the agent_dist directory.
	 *
	 * Never throws, for the same reason AgentDistPublisher does not: a bundle
	 * problem must not abort an unrelated platform publish. It returns a status
	 * and leaves any previous bundle in place.
	 *
	 * @param string $full_site_dir e.g. /var/www/html/joinerytest
	 * @param callable|null $out    line-output callback (publish_output)
	 * @param string|null $source_root where the carried files are read from: the release's build
	 *                    directory (the commit plus what publish built), so an uncommitted edit in
	 *                    the working tree never rides in the bundle. Null reads $full_site_dir.
	 * @return array{status:string, message:string, version:?string, files:int}
	 */
	public static function publish($full_site_dir, $out = null, $source_root = null) {
		$say = function ($msg) use ($out) { if ($out) { call_user_func($out, $msg); } };
		$source_root = rtrim($source_root ?: $full_site_dir, '/');

		$dist_dir = $full_site_dir . '/public_html/agent_dist';
		// Staged in a private temporary folder, never in the site tree. The host
		// converger resets modes in the tree every minute (a copied script is
		// 0644 there and the tree wants 0755), and a mode changed while tar
		// reads the copy fails the build with 'file changed as we read it'.
		$staging  = rtrim(sys_get_temp_dir(), '/') . '/joinery_support_bundle_' . bin2hex(random_bytes(6));
		// The folder older versions staged in, inside agent_dist, is debris.
		PathHelper::deleteTree($dist_dir . '/.support_bundle_staging');

		try {
			$missing = array();
			foreach (self::$contents as $rel) {
				if (!file_exists($source_root . '/' . $rel)) {
					$missing[] = $rel;
				}
			}
			if (!empty($missing)) {
				// A bundle missing a script it declares is not a smaller
				// bundle, it is a bundle that fails on the machine instead of
				// here. Carry the previous one forward and say why.
				$msg = 'Support bundle: WARNING - not rebuilt, these declared files are absent: '
					. implode(', ', $missing);
				$say($msg);
				return self::result('carried', $msg, self::installedVersion($dist_dir), 0);
			}

			// The bundle is signed with the key its consumers' agents carry, and
			// a site that did not build that agent does not hold it. Such a site
			// ships the bundle it received, which rides in agent_dist already.
			$authority = TreeManifestPublisher::authority($full_site_dir);
			if (!$authority['may_sign']) {
				$msg = 'Support bundle: not rebuilt - ' . $authority['reason'] . '; the bundle received from '
					. 'upstream carries forward';
				$say($msg);
				return self::result('carried', $msg, self::installedVersion($dist_dir), 0);
			}

			if (!is_dir($dist_dir) && !mkdir($dist_dir, 0755, true)) {
				throw new Exception("cannot create {$dist_dir}");
			}

			if (!mkdir($staging, 0700, true)) {
				throw new Exception("cannot create staging dir {$staging}");
			}

			foreach (self::$contents as $rel) {
				$target = $staging . '/' . $rel;
				if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true)) {
					throw new Exception("cannot create the directory for {$rel}");
				}
				if (!copy($source_root . '/' . $rel, $target)) {
					throw new Exception("cannot copy {$rel} into the bundle");
				}
				// Scripts ship executable; nothing here ships setuid. The agent
				// masks the mode on unpack regardless, so this is what the
				// bundle MEANS rather than what enforces it.
				chmod($target, 0755);
			}

			// Signed with the staging directory as its own root, so the paths
			// recorded are exactly the site-root-relative ones the primitives
			// declare — the bundle root stands in for a site root.
			$manifest = TreeManifestPublisher::write($staging, $staging, $authority['keys']);

			$version = substr(hash_file('sha256', $manifest['manifest']), 0, 16);
			$current = self::installedVersion($dist_dir);
			// The same files are not the same bundle when another key signed
			// them: after a key rotation the bundle built with the old key is
			// refused by every machine that has retired it (release_key_rotation
			// rehearsal B4). An Ed25519 signature is deterministic, so the same
			// body under the same key gives the same bytes.
			$signed_here = trim((string)@file_get_contents($staging . '/' . TreeManifestPublisher::SIGNATURE_NAME));
			if ($current === $version && file_exists($dist_dir . '/' . self::BUNDLE_NAME)
					&& self::bundledSignature($dist_dir . '/' . self::BUNDLE_NAME) === $signed_here) {
				PathHelper::deleteTree($staging);
				$msg = "Support bundle: {$version} already bundled - unchanged";
				$say($msg);
				return self::result('skipped', $msg, $version, count(self::$contents));
			}

			$tarball = $dist_dir . '/' . self::BUNDLE_NAME;
			// Built into a temporary name and moved, so a failed tar never
			// replaces a working bundle with a truncated one.
			$temp_tar = $tarball . '.new';
			if (file_exists($temp_tar)) {
				unlink($temp_tar);
			}
			// One tree, one byte string: sorted members, epoch mtimes, no owner,
			// normalised modes, and gzip without a name or timestamp. The bundle
			// is hashed into the core manifest and named in the release
			// statement, so a verifier rebuilding it from the commit must get
			// these bytes (spec release_transparency D2).
			$cmd = sprintf('set -o pipefail; tar --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner --mode=u+rwX,go+rX,go-w -cf - -C %s . | gzip -n > %s',
				escapeshellarg($staging), escapeshellarg($temp_tar));
			$tar_out = array();
			exec('bash -c ' . escapeshellarg($cmd) . ' 2>&1', $tar_out, $exit_code);
			if ($exit_code !== 0 || !file_exists($temp_tar)) {
				throw new Exception('tar failed: ' . implode(' | ', array_slice($tar_out, -3)));
			}
			if (!rename($temp_tar, $tarball)) {
				@unlink($temp_tar);
				throw new Exception('cannot move the new bundle into place');
			}
			chmod($tarball, 0644);

			// What the artifact endpoint hands a machine that asks what is on
			// offer. The sha256 here lets an agent skip a download it already
			// has; it is NOT what makes the bundle trustworthy — the signature
			// inside it is, verified against a key this plane does not hold.
			$info = array(
				'version' => $version,
				'file'    => self::BUNDLE_NAME,
				'sha256'  => hash_file('sha256', $tarball),
				'bytes'   => filesize($tarball),
			);
			if (file_put_contents($dist_dir . '/' . self::INFO_NAME,
					json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
				throw new Exception('cannot write ' . self::INFO_NAME);
			}
			chmod($dist_dir . '/' . self::INFO_NAME, 0644);

			PathHelper::deleteTree($staging);

			$msg = "Support bundle: built {$version} (" . count(self::$contents) . ' files, '
				. round($info['bytes'] / 1024) . ' KB)';
			$say($msg);
			return self::result('built', $msg, $version, count(self::$contents));
		} catch (\Throwable $e) {
			PathHelper::deleteTree($staging);
			$msg = 'Support bundle: WARNING - ' . $e->getMessage() . '; previous bundle (if any) carried forward';
			$say($msg);
			return self::result('carried', $msg, self::installedVersion($dist_dir), 0);
		}
	}

	/** The manifest signature inside a bundle tarball, trimmed, or '' when it cannot be read. */
	public static function bundledSignature($tarball) {
		if (!is_file($tarball)) {
			return '';
		}
		$out = array();
		exec(sprintf('tar -xzOf %s %s 2>/dev/null', escapeshellarg($tarball),
			escapeshellarg('./' . TreeManifestPublisher::SIGNATURE_NAME)), $out, $exit_code);
		return $exit_code === 0 ? trim(implode("\n", $out)) : '';
	}

	/** The version of the bundle already in agent_dist, or null. */
	public static function installedVersion($dist_dir) {
		$info = self::info($dist_dir);
		return $info ? ($info['version'] ?? null) : null;
	}

	/**
	 * Read the bundle's info record. The artifact endpoint's source of truth
	 * for what this plane has to offer.
	 */
	public static function info($dist_dir) {
		$raw = @file_get_contents(rtrim($dist_dir, '/') . '/' . self::INFO_NAME);
		if ($raw === false) { return null; }
		$info = json_decode($raw, true);
		return is_array($info) ? $info : null;
	}

	/** The declared contents, for tests and for anyone auditing what a relay can be asked to run. */
	public static function declaredContents() {
		return self::$contents;
	}

	private static function result($status, $message, $version, $files) {
		return array('status' => $status, 'message' => $message, 'version' => $version, 'files' => $files);
	}

}
