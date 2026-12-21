<?php
/**
 * node_detail — Overview tab partial.
 *
 * Included by views/admin/node_detail.php in the shell's scope; the shell
 * owns node loading, the tab whitelist, and the permission gate. Lives under
 * includes/ (not views/) so it is not reachable as a standalone URL.
 *
 * In scope: $node, $page, $session, $base_url, $node_name, $page_regex,
 * $skip_joinery, $tab.
 *
 * @version 1.143 - Hosted at reads "Not recorded" for a node nothing places, and its form offers that until one is chosen
 * @version 1.142 - Remove Permanently of a machine of ours whose agent moved away says it keeps running, and asks for
 *                no confirmation that it was deleted (NodeRemoval 1.9)
 * @version 1.141 - a line for the modules the kernel never loads (host report 1.66 never_load): all refused, or what
 *                  differs on this machine
 * @version 1.140 - the Security box says SSH login is off for every account where sshd refuses them all (host report
 *                 sshd.deny_users); Turn off root login and the Emergency root access box are gone
 *                 (specs/remove_emergency_root_access.md)
 * @version 1.139 - Services: a Left from older versions row (host_report 1.64 installed_leftovers), only where something is still there
 * @version 1.138 - Services: a Mail helpers row (host_report 1.63 mail_helpers): which of the mail plugin's root helpers are installed, their version, and a warning for one that is not root's alone
 * @version 1.137 - Clear is offered for a failed cloud-init unit (clearable_units_for); Why? is not, since its journal is not read
 * @version 1.136 - Data root: a folder that could not be locked or reached is tried again every minute, and the line says so
 * @version 1.135 - Data root: a line where the folder underneath it is not locked (host_report 1.61)
 * @version 1.134 - Actions: Run Database Update, the site's schema pass alone (update_database, agent 1.150.3)
 * @version 1.133 - Site tasks: how many are switched on, failed on the last run, never ran or lost their code (check_status cron_health, agent 1.150.1)
 * @version 1.132 - the Host card says when the machine booted and how the run before it ended (host_report 1.60)
 * @version 1.131 - a kernel line says when its events first and last appeared (host_report 1.59)
 * @version 1.130 - Settings: a fixed list of the site's own settings, each in its shape (check_status settings, agent 1.149.4)
 * @version 1.129 - beside a bare-metal server's data root (disk_pool.root_keeps_bytes) the Disk bar is coloured by free
 *                 space (red under 1 GB, amber under 2 GB), not by share: the data root's file fills that disk to its
 *                 last 3 GB by design. The Data root bar is red by the agent's rule for one (under 10%, under 5 GB, or
 *                 a quarter of a small one)
 * @version 1.128 - services on old code that only a reboot moves (RebootWhenQuietRunner::services_owing_reboot) read as a
 *                  reboot owed, with the reboot task's words; the rest as picking up new code at their next restart
 * @version 1.127 - Retry Install's confirmation says a server made again keeps its addresses where its provider can carry them over
 * @version 1.126 - the install banner reads the site's run (SiteRolloutPayload): its status, a failure's reason and the end of
 *                  the server's log; Retry Install says the server is re-imaged or made again
 * @version 1.125 - Retry Install's confirmation says what a retry does: it overwrites the partial site (install.sh -y), and
 *                  names no SSH step to a server this node holds no key for
 * @version 1.124 - an Email line (check_status's email, agent 1.139.0) and a Mailbox line counting the reports this
 *                 week the site could not read (mailbox_status unread_reports; specs/agent_words_outbox_email_window.md)
 * @version 1.123 - the Host card says how full the connection table is (host_report 1.47); 80% or more is a warning, as
 *                  plane:connection_table raises it
 * @version 1.122 - the Errors (24 h) note: a current release does not record scripts a browser extension added (CspReport 1.3)
 * @version 1.121 - the site reports a different address: a notice with Update the address (use_reported_site_domain)
 * @version 1.120 - a Backups line saying backups are not included for a server its owner added without the bundle;
 *                 a Setup line after Agent: the site's setup wizard progress (SetupProgressView, specs/wizard_help_from_getjoinery.md)
 * @version 1.118 - the SSL Setup card stays away when the machine reports a CA-signed certificate for the site's name, so an unmonitored node with HTTPS is not told it has none
 * @version 1.117 - AI credit: the site's state, spend, free usage, bought credit and cap, with Retry AI setup and Add credit (specs/hosted_ai_credit.md)
 * @version 1.116 - the reboot waiting words find the hosted sites themselves (RebootWhenQuietRunner 1.1)
 * @version 1.115 - automatic reboot: why a machine owing a reboot waits, the last reboot marked automatic, and the When quiet / Nightly window only / Never setting (specs/automatic_reboot_when_quiet.md)
 * @version 1.114 - Errors (24 h): the site's error table counted by kind (check_status errors_24h, agent 1.127.0)
 * @version 1.113 - names the variables node_detail.php sets; the gateway, containers and SSL words are set on every path
 * @version 1.112 - Email setup: a failed hosted mail leg shows why and offers Retry email setup (hosting_after_purchase E2)
 * @version 1.111 - Bring back asks Access::permits(10) instead of comparing the level inline
 * @version 1.110 - a shut-down Starter site shows Bring back (level 10) once a subscription pays for it again (O3)
 * @version 1.109 - a held Starter site marked ready to remove says so, and its Permanently Delete Site names the host's
 *                 hold as the gate (hosting_paid_launch B1)
 * @version 1.108 - Suspension: Suspend (with the reason the customer is emailed) and Unsuspend for a hosted site,
 *                 with the open suspension's record and what the host answered to a Starter stop; a suspended
 *                 site's container offers no Start (HostedSuspensions, hosting_launch S6, reviewer2 B1 B2)
 * @version 1.107 - Plugins shows each one's host setup where it is not installed (refused with its reason, failed, not run), and a Themes row; the tab's words name mailbox_status
 * @version 1.106 - no Move to customer's Linode panel on a Starter site: it has no server of its own (B8, hosting_launch S3 run)
 * @version 1.105 - the sentinel alarm links to the node's replace-after-a-break-in list
 * @version 1.104 - a Vault key safety row: the node's unmet vault host checks, by name, and the ones it could not read (security_weak_spots_2026_11 WP3)
 * @version 1.103 - no inline script or handlers: confirms are kit attributes, Hold stopped is data-jy-prompt, the rest assets/js/node-overview.js
 * @version 1.102 - Recovery key box: a decline past its day says a confirmation waits; Recorded only when the keys match
 * @version 1.101 - the Recovery key box says a proven key not yet recorded is recorded within a minute, not that there is none,
 *                  and a declined change says it was declined
 * @version 1.100 - a Recovery key box: root's record of the site's recovery key beside the site's own
 * @version 1.99 - the never-do box shows the alarm (Mark safe) and Changes to review (Clear) apart
 * @version 1.98 - the never-do box reads Security sentinel: suspicious activity, its button Mark safe (not red)
 * @version 1.97 - Recent jobs leaves out completed routine never-do checks
 * @version 1.96 - a node being deleted reads "Being deleted", not "Switched off by its owner"
 * @version 1.95 - Never-do check in the Security box: what the machine holds unexplained, and Accept behind a confirm
 * @version 1.94 - Update/Delete relay open the Relay section on the mailbox Server tab
 * @version 1.93 - a machine with no site says whose logs it reads; its mail gateway offers no Why? (unit_journal_readable_units_for)
 * @version 1.92 - Why? and Clear are offered for a unit this node's agent accepts (unit_journal_units_for)
 * @version 1.91 - a Backups row (IncidentBackupVerdict); one Refresh button (refresh_status) in place of Check Status and Host Report; the page under the gauges is two lists of one-line rows that open to the full account: Status
 *                 (incidents, services, certificates, machine, agent, security, recent jobs; a problem opens by
 *                 itself) and Details and configuration (PHP, PHP workers, plugins, databases, connection, reverse
 *                 DNS), closed; Install Report, Compare edge and direct, Logs, Diagnose and repair and the machine's
 *                 questions (Listening ports, Network, Web workers, Site state records, All containers, What is using
 *                 the disk, Spam learning) are the Diagnostics tab. A SYN queue overflow reads as answered with SYN cookies, nothing dropped
 *                 (tcp_syncookies is pinned on); services still on replaced code read as finishing at the next reboot
 * @version 1.90 -the Emergency root access box offers its holder Reveal root password and Retire, and a Docker host's node
 *                 finds its machine's provision by address
 * @version 1.89 - Turn off root login in the Security box (disable_root_login, agent 1.95.0), behind the confirm dialog,
 *                 or the reason it is not offered (specs/implemented/beta_break_glass_root_access.md 5.3)
 * @version 1.88 - Emergency root access box: a root password kept for the beta (kept, its holder, the owner's answer) and
 *                 every reveal and retire of it, whatever the row's state (specs/implemented/beta_break_glass_root_access.md 3.5)
 * @version 1.87 - Health shows PHP's workers: how many at once, sized from what memory and CPUs, or PHP's
 *                 packaged figure named as unsized; the host reserve beside what the rest of the machine
 *                 holds; and a PostgreSQL restart pending (host_report 1.39, specs/php_fpm_sizing_bare_metal.md)
 * @version 1.86 - Reverse DNS names both addresses, the IPv4 alone or the IPv6 alone, chosen on the form (B70)
 * @version 1.85 - Compare edge and direct (EdgeOriginProbe) beside Host Report; Network (net_health, host only) and
 *                 Web workers (web_workers) beside Listening ports (agent 1.93.0); the kernel line names connections
 *                 dropped (conntrack_full, syn_flood) (specs/slow_request_diagnosis_words.md)
 * @version 1.84 - the Logs box counts problem lines in the error log since a time (site_log_count)
 * @version 1.83 - Test releases here first (mgn_rollout_first) on a site's settings form
 * @version 1.82 - the Cloud server panel shows the daily watch's match on any provider's account, Hetzner's too (B40)
 * @version 1.81 - the Reverse DNS panel shows what the node's IPv6 answers as well as its IPv4 (B33)
 * @version 1.80 - a node whose agent moved away is not offered Connect agent or Reverse DNS: the machine is
 *                managed elsewhere
 * @version 1.79 - the security fixes a machine waits for and what still runs replaced code (host_report 1.37), and a PHP
 *                card: the packages and whether each php-fpm runs the installed binary (check_status, agent 1.88.0)
 *                (fleet_security_patching WP1), with Install security updates now on a site container (WP3)
 * @version 1.78 - Refresh now (refresh_site_containers, agent 1.88.0) beside the site containers' OS line: the nightly
 *                replacement started now; the line says when a run is under way, and on a host running site
 *                containers that has never checked, says so (fleet_security_patching WP4)
 * @version 1.77 - Install security updates now (install_security_updates, agent 1.87.0) beside when they last ran
 * @version 1.76 - Site state records (site_state_report, agent 1.86.0) beside Listening ports under Machine
 * @version 1.75 - a site container being replaced says so; a Replace button replaces one on a fresh image now
 *                (recreate_site); a line says when the host last checked for fixes to its sites' OS, what was
 *                pending, what its last run replaced and any hold (specs/multi_tenant_host_hardening.md D9)
 * @version 1.74 - a self-signed served certificate reads self-signed in amber, not its days left in green
 * @version 1.73 - the kernel line counts kernel warnings, and a line says whether the kernel holds every pinned
 *                setting (specs/multi_tenant_host_hardening.md WP1, D7)
 * @version 1.72 - a data root stopped by hand says so, when and with what, instead of not mounted (reviewer2 B17 D2)
 * @version 1.71 - Release keys: the keys the site and the agent trust, beside the ones this management node expects
 *                (the status check's release_trust, specs/release_key_rotation.md R6)
 * @version 1.70 - a retired source that is a container says what it is: held stopped on its host, removed from it by
 *                Permanently Delete Site, then from here by Remove Permanently (site_container_engine B28)
 * @version 1.69 - Remove Permanently of a container site whose host has no node here asks for its host machine's
 *                 address (NodeRemoval::host_attest_text); it was refused for ever, so the site could only be hidden (B76)
 * @version 1.68 - the Hide confirmation says the node's cloud server stays recorded (B71)
 * @version 1.67 - settings ask whether this node's incidents send alerts (ManagedNode::ALERTS)
 * @version 1.66 - the Machine box asks what the machine listens on, lists every container on a Docker host, and
 *                 reboots it behind a confirm (agent 1.76.0), saying when the last reboot was asked and whether the
 *                 machine came back; the Data root gauge names its script's version and any service kept there
 *                 with no drop-in; a Plugins card lists the site's plugins (check_status) with Spam learning
 * @version 1.65 - the provision's data root line reads what the machine reports now, as the encryption section does (B44)
 * @version 1.64 - Services: a Mail apps gateway row (host_report 1.20 mail_gateway) with Restart and Why?
 * @version 1.63 - Hosted at no longer says '(not hosted by us)' twice for a machine hosted elsewhere
 * @version 1.62 - under the address, a provision's one line: "Data root: encrypted by us · provider's disk encryption: off"
 *                 (or on / unknown), shown once it knows (specs/hosted_data_promise_disk_encryption.md D1a)
 * @version 1.61 - the Encrypted data root card (overview_encryption.php): its state, what this management node holds
 *                 for it, enrol it here, unlock it from here (specs/hosted_data_promise_disk_encryption.md WP2, WP8)
 * @version 1.60 - Remove Permanently names the machine's own cloud account (cloud_accounts_list)
 * @version 1.59 - a host with no data root offers Move its data onto the data root where its agent has
 *                 data_root_migrate (one_data_root WP4); never a site container. A data root declared and
 *                 not mounted (host_report 1.18) says so instead
 * @version 1.58 - the disk allowance's help says it needs a multi-tenant host: every new Docker host has a data root
 * @version 1.57 - the disk_pool gauge is labelled Data root: host_report reports the host's data root, /srv/joinery, under
 *                 that key (one_data_root WP1)
 * @version 1.56 - the SSH Key Path is required only for a node with no paired agent; a node the agent manages has no
 *                SSH to configure, and the form refused to save its slug or name without one
 * @version 1.55 - Actions offers Hide from Dashboard / Restore to Dashboard and Remove Permanently (live or hidden,
 *                through NodeRemoval's guards, an attestation where this management node cannot ask the provider);
 *                the connection settings show and edit Hosted at
 * @version 1.54 - the backup target is shown with a Move link to the Backups tab; it is no longer a field of the
 *                connection form (storage spaces, specs/storage_targets.md WP4); the delete guard counts what the
 *                node's spaces hold
 * @version 1.53 - the backup target select lists every target not deleted (the node's own even when switched
 *                 off, so a save never clears it), blank says Local only and means it, and providers show
 *                 by label (specs/storage_targets.md S10)
 * @version 1.52 - a node with no record of its cloud server has Adopt cloud server where Reverse DNS would be
 *                (test_cloud_account_and_prod_management WP9)
 * @version 1.51 - a Docker host's Site containers has Change a site's limits (memory, CPU ceiling, disk
 *                 allowance) where its agent has site_limits (multi_tenant_docker_hosts WP6); a host with a
 *                 disk pool shows it as a gauge of its own, Docker disk pool (reviewer2 B2)
 * @version 1.50 - while the outbound limits are off, the figures turning them on brings back (and the
 *                 site picker in Set the figures); a site whose own figures this management node set says so
 * @version 1.49 - the outbound limits' figures in force, who set them, and each site whose own differ; the
 *                 limits turned on or off, and their figures set, from here (node_outbound_and_transfer WP5)
 * @version 1.48 - the outbound limits include each site's speed ceiling (node_outbound_and_transfer WP4); a
 *                 machine where tc refused part of it says so
 * @version 1.47 - a site container on a host can be held stopped, with the reason why, and started again; a held
 *                 site's own page says who held it, when and why (multi_tenant_docker_hosts WP7)
 * @version 1.46 - a script edited on this management node and not yet published warns as one committed does
 * @version 1.45 - the machine's outbound connection limits (host_report 1.11, node_outbound_and_transfer
 *                 WP3): on, off, or not in force and why; a site whose limits dropped packets since the
 *                 last report is amber, and a site container they do not cover says so
 * @version 1.44 - a site container held stopped (a switch-over's old container) reads Held stopped, with no Restart
 * @version 1.42 - a pending reboot names when it was asked for, and is amber only once it has
 *                 waited more than a day: a multi-tenant host takes its own the night an update
 *                 asks, so a day's wait is one that did not happen (host_report 1.8)
 * @version 1.41 - a removed old container whose host still holds its certificate offers Remove it from the host
 * @version 1.40 - the old machine's Site line reads moved only when the domain also reaches the new server; the
 *                 delete confirmation says so
 * @version 1.39 - Health shows the machine's outbound transfer this month against its allowance
 *                (specs/node_outbound_and_transfer.md WP1)
 * @version 1.38 - a script committed after the last publish (unpublished_file) shows as a warning, not a refusal
 * @version 1.37 - each site container shows its own figures (memory, peak, CPU, traffic, disk,
 *                 processes, an amber count of out-of-memory kills) on its server's page, and a
 *                 container site's page shows its own line from its server's report
 * @version 1.36 - the old machine of a switch-over shows beside its site whether the domain still reaches it
 *                 (MovedSiteCheck): the stored answer at once, asked again when stale, and Check again
 * @version 1.35 - Permanently Delete Site on the old machine of a switch-over says the host checks the domain
 *                 left instead of asking the site to approve (site_copy.md WP14)
 * @version 1.34 - the move panel asks CustomerCloudProvision::is_sold()
 * @version 1.33 - the Move to customer's Linode panel on a Managed site's node: the transfer check, run when the
 *                 tab opens, with Re-check and Start, and the transfer's state linked to its queue row
 *                 (specs/managed_to_self_hosted_transfer.md §6); a moved site's Reverse DNS panel says it is the customer's
 * @version 1.32 - the Cases card is the Incidents card (incident_triage.md WP1): this node's incidents, linked
 *                 to their own pages, and the alert under the header counts what needs a person by the header line's rule
 * @version 1.31 - every time on the page reads as an age (LibraryFunctions::time_ago): minutes, hours, days with
 *                 the time of day, the date beyond a week; a quiet site's scheduled tasks read as held, never as
 *                 the last-run time its database carries from before it went quiet; a live site's last run is told
 *                 against the status check that measured it, not against now
 * @version 1.30 - the page leads with the node at a glance (node number, address, site, release, OS, how long it has
 *                 run); Health shows bars for disk, memory, swap and load, and each service running or not; the
 *                 agent and the machine's security each have their own box; disk and memory are shown once
 * @version 1.29 - the Host card says a quiet site's PHP-FPM is quiet (host_report 1.6); the copy banner links to its source's Copy tab; the retired banner says removing the row does not delete the server
 * @version 1.28 - a banner for each of the site copy's install states (copy, switching, retired), and the
 *                 certificate card's DNS check skips any node in an install state
 * @version 1.27 - Remove from Dashboard's confirmation says what else goes with the node, and what is kept
 * @version 1.26 - the Service box reads a DNS server's source_ok only; no DNS server reports db_connected
 * @version 1.26 - a node whose deployment files differ offers Put them all back (repair_release_files, agent
 *                 1.79.0) above the per-file Restore signed copy, and the Agent box names recipe release_files
 * @version 1.25 - the Service box reads a DNS server's source_ok (site reachable/unreachable), and
 *                 db_connected only from a 1.8 server that reports it instead
 * @version 1.24 - specs/agent_recipes_and_vocabulary.md: services answer/Restart, served certificates, site
 *                 containers, sshd's widened settings; config/page/table/installer/reset forms; a paired node
 *                 lacking any word this tab offers shows the one "needs a newer agent" state (AgentVocabulary)
 * @version 1.23 - the Machine box names the operating system and the release upgrade the node's own
 *                 check last offered, with the date of that check
 * @version 1.23 - a node whose deployment files differ from its release lists them with Restore signed copy
 *                (restore_release_file), each a confirmed single-button POST
 * @version 1.22 - a Plugin Checks card: each plugin check the node records for fleet reporting,
 *                 naming any that does not pass (the same list that fails the node's badge)
 * @version 1.21 - a Clear button beside each failed unit on the compiled list (reset_failed_unit),
 *                 with a confirm that says what it does and does not do
 * @version 1.20 - the Logs picker offers what this node's agent will answer about
 *                 (JobCommandBuilder::site_log_files_for), so the PostgreSQL entry appears only
 *                 on an agent that has it
 * @version 1.19 - the Host card asks the two new questions: Why? beside a failed unit
 *                 (unit_journal) and What is using it? beside the disk figures (disk_usage);
 *                 the Machine box shows free space, inode use and any kernel event the node counted
 * @version 1.18 - the Logs box: read a log file or a log table from a node whose agent ships site_log /
 *                log_table_tail; shown disabled with the owner's reason when the node last reported
 *                its log-access switch off (specs/agent_log_access.md §4)
 * @version 1.17 - the not-applicable caption covers both reasons a recipe does not tick here: a container agent
 *                 whose recipe's subject is the host, and a machine with no site whose recipe's repair is an
 *                 installer the support bundle does not carry (agent_supervision)
 * @version 1.16 - the recipe line carries what each check last said (fail2ban (armed, check: fail)) as the
 *                 agent reported it at its last poll, so a failing recipe is visible before its case
 * @version 1.15 - Run Plugin Installers is shown only for a node with a site (a machine with no site has
 *                 no plugins to have installers); Run Host Housekeeping stays for every node with the word,
 *                 since on a machine it now runs the runner's --machine mode; the recipe line explains a
 *                 not-applicable mode (a container agent whose recipe's subject is the host)
 * @version 1.14 - the Cases card, under the Host card: the cases this node's agent opened, open first, then
 *                 closed, each with a human's note and a mark-read control (IncidentCaseCard); shown for every
 *                 node with an agent, so a node with no case says so
 * @version 1.13 - the Host card opens with the node's recipe list and each recipe's mode (report-only
 *                 or armed), as the agent reported it at its last poll, so a person can see from the
 *                 node page that a node is checking on its own clock and whether it acts
 * @version 1.12 - Run Host Housekeeping in the Actions dropdown, beside Run Plugin Installers, for a
 *                 node whose agent ships host_converge: fail2ban housekeeping now, as root, through
 *                 the host runner
 * @version 1.11 - the Host card: the machine as the host_report observe word last described it
 *                 (expected units and their state, failed units, jails with ban counts, SSH auth
 *                 failures as a count, sshd posture, reboot-required, unattended-upgrades, when it
 *                 was read), every value escaped, unknown shown as unknown; a Host Report button
 *                 beside Install Report for a node whose agent ships the word
 * @version 1.10 - the Memory card shows swap used beside memory used, a swapless box saying so
 * @version 1.9 - Install Report button beside Check Status, for a node whose agent ships
 *                install_report.
 * @version 1.8 - the health badge and the measured-at line read the fold's per-key provenance, so
 *                figures too old to judge health by grey the badge out instead of colouring it green
 * @version 1.8 - Permanently Delete Site is offered for container sites (the removal runs on the
 *                host's agent, so SSH plays no part in the gate); a dedicated machine gets the
 *                provider-deletion note instead
 * @version 1.7 - the Actions item leads to the API Keys tab: either the pending join requests to
 *                review, or the connect instructions (enrollment starts on the node — Phase 1.5)
 * @version 1.6 - Actions menu offers agent pairing (superadmin, unpaired nodes) — posts the existing
 *                pair_agent action and lands on the API Keys tab where the one-time token is shown
 * @version 1.5 - DNS publish box above the Reverse DNS panel
 * @version 1.4 - Permanently Delete Entry: when offsite backups still exist for the slug, the menu item
 *                shows a "removal not allowed" alert up front instead of the type-to-confirm box
 * @version 1.3 - Danger Zone onclick values are htmlspecialchars(json_encode(), ENT_QUOTES) — a raw
 *                json_encode string embeds a double quote that closed the double-quoted onclick attribute,
 *                so Permanently Delete Site/Entry silently did nothing when clicked
 * @version 1.2 - Danger Zone: a removed node is offered the host teardown only when this management
 *                node once saw a live site here (status/version/uptime); otherwise a note + purge only
 * @version 1.1 - Danger Zone: two-tier delete (Remove from Dashboard / Permanently Delete Site),
 *                plus Permanently Delete Entry (purge_node) on an already-removed node
 * @version 1.0
 */
/**
 * Set by views/admin/node_detail.php, which includes this tab.
 * @var AdminPage $page
 * @var SessionControl $session
 * @var string $base_url
 */
?>
<form id="nodeActionCheckStatus" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="refresh_status">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<form id="run_plugin_installers_form" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="run_plugin_installers">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<form id="update_database_form" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="update_database">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<?php foreach (['nodeActionRebootMachine' => 'reboot_machine',
	'nodeActionNeverDoAccept' => 'never_do_accept',
	'nodeActionNeverDoClear' => 'never_do_clear',
	'nodeActionInstallSecurityUpdates' => 'install_security_updates',
	'nodeActionRefreshSiteContainers' => 'refresh_site_containers'] as $form_id => $form_action) { ?>
<form id="<?php echo $form_id; ?>" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="<?php echo $form_action; ?>">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<?php } ?>
<form id="host_converge_form" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="host_converge">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<form id="data_root_migrate_form" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="data_root_migrate">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<?php
	// The site moved to another domain (manage_domain.sh) and its agent says
	// so, but the address on record did not follow: say so, and offer to
	// update it. Never changed on its own: a typed address may be deliberate.
	$reported_domain = $node->reported_site_domain_mismatch();
	if ($reported_domain !== null) {
		$reported_refusal = ManagedNode::site_domain_refusal($node, $reported_domain);
		echo '<div class="alert alert-warning"><div><strong>The site reports a different address.</strong> '
			. 'Its agent says the site now answers at <code>' . htmlspecialchars($reported_domain) . '</code>, but this record says '
			. '<code>' . htmlspecialchars((string)$node->get('mgn_site_url')) . '</code>, which uptime checks, certificates and copies use.';
		if ($reported_refusal === null && !Access::permits(SmActionLevels::level('node_detail', 'use_reported_site_domain'), $session)) {
			echo ' Someone who can edit this site can update it.</div></div>';
		} elseif ($reported_refusal === null) {
			echo '</div><form method="post" action="' . $base_url . '" class="jy-mt-2">'
				. '<input type="hidden" name="action" value="use_reported_site_domain">' . SmAdminCsrf::field()
				. '<button type="submit" class="btn btn-sm btn-primary">Update the address to https://' . htmlspecialchars($reported_domain) . '</button>'
				. '</form></div>';
		} else {
			echo ' It cannot be updated to it: ' . htmlspecialchars($reported_refusal) . '.</div></div>';
		}
	}

	// Status summary card
	$status_data = $node->get('mgn_last_status_data');
	if (is_string($status_data)) {
		$status_data = json_decode($status_data, true);
	}
	// When the figures below were last MEASURED, which is not when a check last
	// ran: a probe can reach a node, learn nothing from it, and stamp
	// mgn_last_status_check on the way past. The fold records a measurement time
	// per key; that column is the fallback for a node whose blob predates it.
	$last_check = JobResultProcessor::status_last_measured($status_data)
		?: $node->get('mgn_last_status_check');

	// The three readings the badge is computed from. Named here because the badge
	// is exactly as current as the stalest of them.
	$badge_keys = array('disk_usage_percent', 'postgres_status', 'load_1m');
	$figures_stale = JobResultProcessor::status_figures_are_stale($status_data, $badge_keys);

	$last_check_job = ManagementJob::latestForNode($node->key, 'check_status');
	$last_job_failed = $last_check_job && $last_check_job->get('mjb_status') === 'failed';

	if ($last_job_failed) {
		$status_color = 'danger';
	} elseif (!$last_check || !$status_data) {
		$status_color = 'secondary';
	} elseif ($figures_stale) {
		// Grey, not green. Green is a claim about the node right now, and these
		// numbers are too old to support it — a node that filled its disk a month
		// after its last real status check showed green the whole time.
		$status_color = 'secondary';
	} elseif (
		(isset($status_data['disk_usage_percent']) && $status_data['disk_usage_percent'] > 90) ||
		(isset($status_data['postgres_status']) && $status_data['postgres_status'] !== 'accepting connections')
	) {
		$status_color = 'danger';
	} elseif (
		(isset($status_data['disk_usage_percent']) && $status_data['disk_usage_percent'] > 80) ||
		(isset($status_data['load_1m']) && $status_data['load_1m'] > 5)
	) {
		$status_color = 'warning';
	} else {
		$status_color = 'success';
	}

	// The machine as its agent last described it (host_report), sanitised
	// once here for the header, the health box, the agent and security boxes.
	$host_report = $node->get('mgn_last_host_report');
	if (is_string($host_report)) { $host_report = json_decode($host_report, true); }
	$host_report_time = trim((string)$node->get('mgn_last_host_report_time'));
	$hr = is_array($host_report) ? JobResultProcessor::sanitise_host_report($host_report) : null;
	$hr_str = function ($v) { return htmlspecialchars(is_scalar($v) ? (string)$v : 'unknown', ENT_QUOTES, 'UTF-8'); };
	$hr_when = function ($unix) use ($session) {
		if (!is_int($unix)) { return 'unknown'; }
		return LibraryFunctions::time_ago(gmdate('Y-m-d H:i:s', $unix), $session->get_timezone());
	};

	// ── The node at a glance: who it is, where it is, what it runs ──
	echo '<div class="border rounded p-3 mb-3">';
	echo '<div class="d-flex justify-content-between align-items-start gap-3">';
	echo '<div class="d-flex align-items-center flex-wrap gap-2">';
	echo '<span class="badge bg-' . $status_color . '" title="Overall health from the last status check">&bull;</span>';
	echo '<span class="fs-4 fw-semibold">' . $node_name . '</span>';
	echo '<span class="badge bg-secondary">Node #' . (int)$node->key . '</span>';
	if (!$node->is_operational()) {
		echo '<span class="badge bg-' . JobCommandBuilder::install_state_color((string)$node->get('mgn_install_state')) . '">'
			. htmlspecialchars($node->install_state_label()) . '</span>';
	}
	echo '</div>';
	?>
	<?php
	// Permanent-delete-the-SITE is offered whenever the removal can actually be
	// dispatched: a CONTAINER site (not a relay) with a safe site name derivable
	// from node fields — the teardown runs on the host's own agent, so no SSH
	// figures in it. A bare-metal node is a whole machine and gets the
	// provider-deletion note instead of a button that could only refuse.
	// Available for a removed node too — its site may still be running on the
	// host (Hide from Dashboard leaves it up).
	$decommission_site = null;
	$is_container_site = trim((string)$node->get('mgn_container_name')) !== '';
	if (!$node->get('mgn_is_relay') && $is_container_site) {
		try { $decommission_site = JobCommandBuilder::decommission_site_name($node); }
		catch (Throwable $e) { $decommission_site = null; }
	}
	$is_removed = (bool)$node->get('mgn_delete_time');
	// The page cannot SSH to hosts (the web user has no host key), so "does the
	// site still exist?" is answered from evidence this management node already holds:
	// a status check, a read version, or an uptime result all mean a live site was
	// once seen here. With none of that — e.g. an install that failed and never
	// stood a site up — there is nothing to tear down, so a removed node is not
	// offered the host-teardown action (the decommission job would find nothing).
	$site_ever_confirmed = NodeRemoval::site_ever_confirmed($node);

	// Remove Permanently (spec node_hide_and_remove §4). What can be known
	// without asking a provider is said up front: backups still stored (listed
	// from the target, only for a hidden node, as before), a container on a
	// server of ours not yet verified gone, an attestation with nothing to type.
	// The provider is asked only on submit.
	$remove_kind = NodeRemoval::machine_kind($node);
	$remove_hosted_at = $remove_kind === NodeRemoval::MACHINE_NONE
		? CloudAccounts::hosted_at_label(CloudAccounts::hosted_at($node)) : NodeRemoval::account_label($node);
	$remove_block = '';
	$remove_attest = '';
	if ($is_removed) {
		$remove_block = NodeRemoval::backups_refusal($node);
	}
	$attest_host = false;
	if ($remove_block === '' && $remove_kind === NodeRemoval::MACHINE_CONTAINER) {
		$remove_block = NodeRemoval::container_refusal($node);
		// Its host has no node here to remove the container: the person
		// confirms the host machine deleted, by its address (B76).
		if ($remove_block !== '' && ($remove_attest = NodeRemoval::host_attest_text($node)) !== '') {
			$remove_block = '';
			$attest_host = true;
		}
	}
	if ($remove_block === '' && $remove_kind === NodeRemoval::MACHINE_ATTEST) {
		$remove_attest = NodeRemoval::attest_text($node);
		if ($remove_attest === '') {
			$remove_block = 'No instance or address is on record for this machine, so there is nothing to confirm it by. '
				. 'Set its Host to the machine\'s IP address in Connection Settings.';
		}
	}
	// A machine with no site (a Docker host, a relay) is a machine, not a site (B94).
	$remove_what = trim((string)$node->get('mgn_web_root')) !== '' ? 'site' : 'machine';
	$remove_message = 'Remove this ' . $remove_what . ' permanently? Every record of it goes: its jobs and history, its incidents, its provisioning record and its backup storage records. This cannot be undone.';
	if ($remove_kind === NodeRemoval::MACHINE_NONE && CloudAccounts::is_ours($node)) {
		$remove_message .= ' ' . $node->agent_moved_away_text() . ' Its machine at ' . NodeRemoval::account_label($node)
			. ' keeps running and is no longer managed from here; deleting the machine there stays yours.';
	} elseif ($remove_kind === NodeRemoval::MACHINE_NONE) {
		$remove_message .= ' It is hosted at ' . $remove_hosted_at . ': the ' . $remove_what . ' keeps running there and is no longer managed from here.';
	} elseif ($remove_kind === NodeRemoval::MACHINE_PROVIDER) {
		$remove_message .= ' Its machine at ' . $remove_hosted_at . ' must already be deleted: the provider is asked first, and nothing is removed while the machine is still there.';
	} elseif ($remove_kind === NodeRemoval::MACHINE_ATTEST) {
		$remove_message .= ' Its machine at ' . $remove_hosted_at . ' must already be deleted; you confirm that next.';
	} elseif ($attest_host) {
		$remove_message .= ' Its host machine at ' . $remove_hosted_at . ' must already be deleted: its host has no node here to remove the container. You confirm that next.';
	}
	$attest_message = $attest_host
		? 'Nothing here can remove its container: its host has no node on this management node. Confirm you deleted the host machine at ' . $remove_hosted_at . '. Your confirmation is logged.'
		: (HeldCloudAccounts::node_account($node) === null
			// B93: no provision record names the account (a machine joined by
			// hand), so which of our accounts holds it is not known here, even
			// when this management node holds that account's key.
			? 'No record here says which of our cloud accounts this machine is in, so none can be asked whether it is gone.'
				. ' Confirm you deleted it at ' . $remove_hosted_at . '.'
			: 'This management node cannot ask ' . $remove_hosted_at . ' about its machines. Confirm you deleted this machine there.')
			. ' Your confirmation is logged.';
	$attest_is_id = !$attest_host && NodeRemoval::instance_id($node) !== '';
	$attest_machine = $attest_host ? 'its host machine' : 'this machine';

	// Restore is refused while another live site has taken the slug.
	$restore_block = '';
	if ($is_removed) {
		foreach (new MultiManagedNode(['slug' => (string)$node->get('mgn_slug'), 'deleted' => false]) as $slug_holder) {
			if ((int)$slug_holder->key !== (int)$node->key) {
				$restore_block = 'Another site now uses the slug ' . $node->get('mgn_slug') . '.';
			}
		}
	}
	?>
	<div class="btn-group svm-relative">
		<button type="button" class="btn btn-sm btn-primary dropdown-toggle" data-sm-menu-toggle>Actions</button>
		<ul class="dropdown-menu dropdown-menu-end svm-dropdown-menu">
			<li><a class="dropdown-item" href="<?php echo $base_url; ?>&tab=overview&edit=1#connectionSettings">Edit Connection Settings</a></li>
			<?php
			// A machine with no site (a Docker host, a relay) has no plugins,
			// so nothing for this to run; the action would fail closed at the
			// runner. Its host-scope twin, Run Host Housekeeping, stays.
			if (JobCommandBuilder::has_primitive($node, 'run_plugin_installers') && trim((string)$node->get('mgn_web_root')) !== ''): ?>
				<li><a class="dropdown-item" href="#" data-jy-confirm="Run every active plugin's host installer on this node (root, idempotent)? Needed after activating a plugin that configures system services, e.g. the mail stack." data-jy-submit="run_plugin_installers_form">Run Plugin Installers</a></li>
			<?php endif; ?>
			<?php
			// The site's schema pass alone (agent 1.150.3): what an apply runs
			// after its swap, without the redeploy. Not offered for a machine
			// with no site, or for a copy.
			if (JobCommandBuilder::has_primitive($node, 'update_database') && $node->hosts_site()
				&& !in_array(trim((string)$node->get('mgn_install_state')), array('copy', 'switching'), true)): ?>
				<li><a class="dropdown-item" href="#" data-jy-confirm="Run the site's database update on this node? It brings the site's tables and columns in line with the release it already has and runs any migration not yet run. No release is installed, and no column or table is dropped." data-jy-submit="update_database_form">Run Database Update</a></li>
			<?php endif; ?>
			<?php
			// fail2ban housekeeping now, through the host runner: the host_converge
			// operate word. Idempotent, and what the host timer already runs daily;
			// the job's transcript says what it did, and a host_report follows so
			// the Health box shows the machine after the run.
			if (JobCommandBuilder::has_primitive($node, 'host_converge')): ?>
				<li><a class="dropdown-item" href="#" data-jy-confirm="Run fail2ban housekeeping on this machine now, as root, through the host runner? Idempotent: it is what the host timer runs daily, and the transcript shows what it did." data-jy-submit="host_converge_form">Run Host Housekeeping</a></li>
			<?php endif; ?>
			<?php if (Access::permits(10, $session) && !$node->get('mgn_agent_public_key') && $node->agent_moved_away() === null):
				$overview_pending_joins = class_exists('AgentJoinRequest') ? count(AgentJoinRequest::pending()) : 0; ?>
				<li><a class="dropdown-item" href="<?php echo $base_url; ?>&tab=api_keys"><?php
					echo $overview_pending_joins > 0
						? 'Review agent join request' . ($overview_pending_joins > 1 ? 's' : '')
							. ' (' . (int)$overview_pending_joins . ')&hellip;'
						: 'Connect ' . htmlspecialchars($node->get('mgn_name')) . '\'s agent&hellip;';
				?></a></li>
			<?php endif; ?>
			<?php
			// A disposable relay (specs/relay_without_a_shell.md): no shell, no
			// agent, no key. Its whole vocabulary is Update and Delete, and both
			// are the mailbox plugin's acts on its Setup tab, where the relay's
			// row lives; this card only points at them. Present only while the
			// mailbox plugin is active and a relay row names this node.
			$disposable_relay = null;
			if ($node->get('mgn_is_relay') && !$is_removed && PluginHelper::isPluginActive('mailbox') && class_exists('MailboxRelay')) {
				foreach (new MultiMailboxRelay(array('deleted' => false)) as $candidate) {
					if (intval($candidate->get('mrl_mgn_managed_node_id')) === intval($node->key) && $candidate->usesRelayApi()) {
						$disposable_relay = $candidate;
						break;
					}
				}
			}
			if ($disposable_relay !== null): ?>
				<li><span class="dropdown-item-text text-muted small d-block px-3" style="max-width:22rem;white-space:normal;">Disposable relay: no shell, no agent. It is updated by re-imaging and removed by deleting its row; the machine itself is deleted at the provider by hand.</span></li>
				<li><a class="dropdown-item" href="/plugins/mailbox/admin/admin_mailbox_server#relay-section">Update relay&hellip;</a></li>
				<li><a class="dropdown-item text-danger" href="/plugins/mailbox/admin/admin_mailbox_server#relay-section">Delete relay&hellip;</a></li>
				<li><hr class="dropdown-divider"></li>
			<?php endif; ?>
			<li><hr class="dropdown-divider"></li>
			<?php if (!$is_removed): ?>
				<li>
					<form method="post" action="<?php echo $base_url; ?>" id="delete_node_form" style="margin:0;">
						<input type="hidden" name="action" value="delete_node">
						<?php echo SmAdminCsrf::field(); ?>
						<button type="button" class="dropdown-item" data-jy-confirm="Hide this site from the dashboard? The site keeps running on its host and every record is kept; Restore to Dashboard brings it back. Hiding stops the work on it: unfinished jobs are cancelled, its backup storage takes no new backups, any provisioning record and hosted trial from its hosting order are removed (its cloud server stays recorded), and a domain bought for it is parked for its buyer." data-jy-submit="delete_node_form">Hide from Dashboard</button>
					</form>
				</li>
			<?php else: ?>
				<li>
					<?php if ($restore_block !== ''): ?>
						<button type="button" class="dropdown-item" data-jy-alert="<?php echo htmlspecialchars('Restore not allowed. ' . $restore_block, ENT_QUOTES); ?>">Restore to Dashboard</button>
					<?php else: ?>
						<form method="post" action="<?php echo $base_url; ?>" id="restore_node_form" style="margin:0;">
							<input type="hidden" name="action" value="restore_node">
							<?php echo SmAdminCsrf::field(); ?>
							<button type="button" class="dropdown-item" data-jy-confirm="Restore this site to the dashboard? Its agent is accepted again and monitoring resumes. Jobs cancelled when it was hidden stay cancelled, a removed provisioning record stays removed, and a parked domain stays parked." data-jy-submit="restore_node_form">Restore to Dashboard</button>
						</form>
					<?php endif; ?>
				</li>
			<?php endif; ?>
			<li>
				<?php if ($remove_block !== ''): ?>
					<button type="button" class="dropdown-item text-danger" data-jy-alert="<?php echo htmlspecialchars('Removal not allowed. ' . $remove_block, ENT_QUOTES); ?>">Remove Permanently&hellip;</button>
				<?php else: ?>
					<form method="post" action="<?php echo $base_url; ?>" id="purge_node_form" style="margin:0;">
						<input type="hidden" name="action" value="purge_node">
						<input type="hidden" name="confirm_slug" value="<?php echo htmlspecialchars($node->get('mgn_slug')); ?>">
						<input type="hidden" name="confirm_machine" value="">
						<?php echo SmAdminCsrf::field(); ?>
						<?php if ($remove_attest !== ''): ?>
							<button type="button" class="dropdown-item text-danger" data-sm-remove-node
								data-message="<?php echo htmlspecialchars($remove_message, ENT_QUOTES); ?>"
								data-typed="<?php echo htmlspecialchars($node->get('mgn_slug'), ENT_QUOTES); ?>"
								data-attest-message="<?php echo htmlspecialchars($attest_message . ' I deleted ' . $attest_machine . ' at ' . $remove_hosted_at . '. Its ' . ($attest_is_id ? 'instance ID' : 'IP address') . ' is ' . $remove_attest . '.', ENT_QUOTES); ?>"
								data-attest="<?php echo htmlspecialchars($remove_attest, ENT_QUOTES); ?>">Remove Permanently&hellip;</button>
						<?php else: ?>
							<button type="button" class="dropdown-item text-danger" data-jy-confirm="<?php echo htmlspecialchars($remove_message, ENT_QUOTES); ?>" data-jy-confirm-typed="<?php echo htmlspecialchars($node->get('mgn_slug'), ENT_QUOTES); ?>" data-jy-submit="purge_node_form">Remove Permanently&hellip;</button>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			</li>
			<?php if ($decommission_site !== null && (!$is_removed || $site_ever_confirmed)): ?>
				<li>
					<form method="post" action="<?php echo $base_url; ?>" id="decommission_node_form" style="margin:0;">
						<input type="hidden" name="action" value="decommission_node">
						<input type="hidden" name="confirm_site_name" value="<?php echo htmlspecialchars($decommission_site); ?>">
						<?php echo SmAdminCsrf::field(); ?>
						<button type="button" class="dropdown-item text-danger" data-jy-confirm="<?php echo htmlspecialchars(JobCommandBuilder::decommission_is_held($node) && !JobCommandBuilder::decommission_is_moved($node) ? 'Permanently delete this held customer site? Its hosting ended unpaid and its backups were pruned, so nothing of it can be brought back. Its host checks that it has held the container stopped for at least 55 days, then destroys the container, its database and every uploaded file; its mail account is closed and its domain parked for its buyer. This cannot be undone.' : (JobCommandBuilder::decommission_is_moved($node) ? 'Permanently delete the old machine\'s site on its host? It needs a check from the last ten minutes that the domain reaches the new server, and the host checks again that the domain no longer reaches this container. Otherwise nothing is removed. Then it destroys the container, its database, and every uploaded file. Offsite backups are kept. This cannot be undone.' : ($is_removed ? 'Permanently delete the site on the host? If it is still running there, this destroys the container, its database, and every uploaded file. Offsite backups are kept. This cannot be undone.' : 'Permanently delete this site? This destroys the container, its database, and every uploaded file on the host. Offsite backups are kept. This cannot be undone.')), ENT_QUOTES); ?>" data-jy-confirm-typed="<?php echo htmlspecialchars($decommission_site, ENT_QUOTES); ?>" data-jy-submit="decommission_node_form">Permanently Delete Site&hellip;</button>
					</form>
				</li>
			<?php elseif ($decommission_site !== null && $is_removed): ?>
				<li><span class="dropdown-item-text text-muted small d-block px-3" style="max-width:22rem;white-space:normal;">No live site was ever confirmed on this host, so there is nothing to tear down. Use Remove Permanently to remove the record.</span></li>
			<?php elseif (!$node->get('mgn_is_relay') && !$is_container_site && $node->get('mgn_web_root') && $node->agent_moved_away() !== null): ?>
				<li><span class="dropdown-item-text text-muted small d-block px-3" style="max-width:22rem;white-space:normal;"><?php echo htmlspecialchars($node->agent_moved_away_text()); ?> Its machine keeps running<?php echo $node->agent_moved_away()['to'] !== '' ? ' and is managed from there' : '; nothing here records what manages it now'; ?>. Remove Permanently takes only its record here.</span></li>
			<?php elseif (!$node->get('mgn_is_relay') && !$is_container_site && $node->get('mgn_web_root')): ?>
				<li><span class="dropdown-item-text text-muted small d-block px-3" style="max-width:22rem;white-space:normal;">This is a dedicated machine, not a container site. To retire it, delete the instance at its provider, then use Remove Permanently.</span></li>
			<?php endif; ?>
		</ul>
	</div>
	<?php
	echo '</div>';

	// The facts a person looks for first, each where the eye lands.
	$fact = function ($label, $value_html) {
		echo '<div><div class="text-muted small text-uppercase">' . $label . '</div>'
			. '<div class="fw-semibold" style="overflow-wrap:anywhere">' . $value_html . '</div></div>';
	};
	echo '<div class="svm-facts mt-3">';

	$addr_html = '<code>' . htmlspecialchars((string)$node->get('mgn_host')) . '</code>';
	$head_provision = class_exists('CustomerCloudProvision') ? CustomerCloudProvision::latest_for_node($node->key) : null;
	if ($head_provision && trim((string)$head_provision->get('cvp_instance_ipv6')) !== '') {
		$addr_html .= '<div class="small fw-normal"><code>' . htmlspecialchars((string)$head_provision->get('cvp_instance_ipv6')) . '</code></div>';
	}
	// Whose encryption the server's data sits under: ours, the provider's, or
	// unknown (one layer, never two). Said only once the provision knows, and
	// as the machine reports it now, as the encryption section reads it.
	$head_layers = '';
	if ($head_provision) {
		$head_report = json_decode((string)$node->get('mgn_last_host_report'), true);
		$head_layers = $head_provision->data_root_line(is_array($head_report) ? ($head_report['data_root_encryption'] ?? null) : null,
			class_exists('DataRootEncryptionOffer') ? DataRootEncryptionOffer::provider_layer($node) : null);
	}
	// The encryption layers are reference, kept under Details, unless they are
	// two where one is the rule (E4): then they are said here.
	$layers_detail = array();
	if ($head_layers !== '') {
		$layers_detail[] = htmlspecialchars($head_layers);
	}
	if (class_exists('DataRootLayers') && $node->hosts_site()) {
		$head_count = DataRootLayers::of($node);
		if ($head_count['count'] === 2 && !DataRootEncryptionOffer::may_keep_provider_layer($node)) {
			$addr_html .= '<div class="small fw-normal text-warning">' . htmlspecialchars($head_count['line']) . '</div>';
		} else {
			$layers_detail[] = htmlspecialchars($head_count['line']);
		}
	}
	$fact('Address', $addr_html);

	if ($node->get('mgn_site_url')) {
		$head_url = htmlspecialchars((string)$node->get('mgn_site_url'));
		$site_html = '<a href="' . $head_url . '" target="_blank" rel="noopener">' . htmlspecialchars((string)parse_url((string)$node->get('mgn_site_url'), PHP_URL_HOST) ?: $head_url) . ' ↗</a>';
		if (MovedSiteCheck::applies($node)) {
			// The old machine of a switch-over: has its domain left it, and
			// does it reach the new server? The two proofs Permanently Delete
			// Site needs. The page asks again when the stored answers are stale.
			$moved_checking = MovedSiteCheck::settle($node);
			$site_html .= '<div class="small fw-normal" id="movedCheck" data-node="' . (int)$node->key . '"'
				. ' data-ask="' . (!$moved_checking && MovedSiteCheck::is_stale($node) ? '1' : '0') . '"'
				. ' data-checking="' . ($moved_checking ? '1' : '0') . '">'
				. '<div id="movedCheckLabel">' . MovedSiteCheck::label_html($node, $moved_checking, $session->get_timezone()) . '</div>'
				. '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075 mt-1" id="movedCheckAgain">Check again</button></div>';
			// The container is gone but its host still holds the site's
			// certificate, which certbot keeps failing to renew.
			$leftover_certs = MovedSiteCheck::leftover_certificates($node);
			if ($leftover_certs) {
				$cert_host_name = '';
				try {
					$cert_host_name = (string)JobCommandBuilder::decommission_host_node_for($node)->get('mgn_name');
				} catch (Exception $e) {
					// The name only decorates the sentence.
				}
				foreach ($leftover_certs as $cert_name) {
					$site_html .= '<div class="small fw-normal mt-2"><span class="text-warning">Its HTTPS certificate '
						. '<code>' . htmlspecialchars($cert_name) . '</code> is still on ' . htmlspecialchars($cert_host_name ?: 'its host')
						. ', which keeps trying to renew it.</span>'
						. '<form method="post" action="' . htmlspecialchars($base_url . '&tab=overview') . '" class="mt-1">'
						. '<input type="hidden" name="action" value="remove_site_certificate">'
						. '<input type="hidden" name="cert_name" value="' . htmlspecialchars($cert_name) . '">' . SmAdminCsrf::field()
						. '<button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 svm-fs-075">Remove it from the host</button>'
						. '</form></div>';
				}
			}
		}
		$fact('Site', $site_html);
		if (MovedSiteCheck::applies($node)) {
			?>
			<?php
		}
	} elseif ($node->hosts_site()) {
		$fact('Site', '<span class="text-muted fw-normal">no address recorded</span>');
	} else {
		$fact('Site', '<span class="text-muted fw-normal">none: a machine only</span>');
	}

	// What an update from here installs, which can be behind the release this site runs.
	$cp_version = DeploymentHelper::servedVersion() ?: LibraryFunctions::get_joinery_version();
	$node_version = $node->get('mgn_joinery_version');
	$version_cmp = ($cp_version !== '' && preg_match('/^\d+\.\d+\.\d+$/', $node_version ?? ''))
		? version_compare($node_version, $cp_version) : null;
	if ($node_version) {
		$rel = htmlspecialchars($node_version);
		if ($version_cmp === -1) {
			$rel .= ' <span class="badge bg-warning">' . htmlspecialchars($cp_version) . ' available</span>';
		} elseif ($version_cmp === 1) {
			$rel .= ' <span class="badge bg-danger">ahead of this management node</span>';
		} elseif ($version_cmp === 0) {
			$rel .= ' <span class="badge bg-success">current</span>';
		}
		$fact('Release', $rel);
	}

	// The operating system is the same across the fleet: a Details row (added
	// once the row lists exist, below), not a header fact.

	// Up: how long the machine has run, and whether the site answers from outside.
	$up_html = !empty($status_data['uptime']) ? htmlspecialchars((string)$status_data['uptime']) : '<span class="text-muted fw-normal">unknown</span>';
	$uptime_enabled = $node->get('mgn_uptime_enabled');
	$uptime_status  = $node->get('mgn_uptime_last_status');
	$uptime_down    = $node->get('mgn_uptime_down_since');
	if (!$uptime_enabled) {
		$up_html .= '<div class="small fw-normal text-muted">not monitored</div>';
	} elseif ($uptime_status === 'down') {
		$up_html .= '<div class="small text-danger">site down since ' . htmlspecialchars($uptime_down
			? LibraryFunctions::time_ago($uptime_down, $session->get_timezone()) : 'unknown') . '</div>';
	} elseif ($uptime_status === 'locked') {
		$up_html .= '<div class="small text-danger">locked: its data root waits for its key (<a href="#node-data-root-encryption">unlock</a>)</div>';
	} elseif ($uptime_status === 'up') {
		$up_html .= '<div class="small fw-normal text-success">site answering</div>';
	} else {
		$up_html .= '<div class="small fw-normal text-muted">site not yet checked</div>';
	}
	$fact('Running for', $up_html);
	echo '</div>';
	echo '<div class="d-flex align-items-center gap-2 flex-wrap mt-3">';
	if ($last_check) {
		// "Measured", not "checked": the word has to survive the distinction the
		// value now respects, or the honest number reads as the old claim.
		echo '<small class="text-muted">Figures measured '
			. htmlspecialchars(LibraryFunctions::time_ago($last_check, $session->get_timezone()))
			. '</small>';
		if ($figures_stale && $status_data) {
			echo '<small class="text-warning">Too old to judge health by &mdash; Refresh.</small>';
		}
	} elseif (!$status_data) {
		echo '<small class="text-muted">No status check has been run yet.</small>';
	}
	// One Refresh reads both halves: the site's figures (check_status) and the
	// machine's account (host_report), each run on its own every hour anyway.
	echo '<button type="submit" form="nodeActionCheckStatus" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
		. ' title="Read the site and the machine now, instead of waiting for the hourly check">Refresh</button>';
	echo '</div>';

	// The words this tab offers, declared once (AgentVocabulary). A paired
	// node that lacks any of them gets the one standard state, naming what it
	// lacks, where the buttons and forms for them would be - never a blank.
	if ($node->get('mgn_agent_public_key')) {
		$tab_words = ['host_report', 'site_log', 'site_log_count', 'log_table_tail', 'file_head', 'unit_journal', 'reset_failed_unit',
			'disk_usage', 'restart_unit', 'unban_address', 'schema_probe', 'run_installer', 'page_probe', 'reclaim_managed_file',
			'listening_sockets', 'container_inventory', 'reboot_machine', 'mailbox_status', 'site_state_report',
			'install_security_updates', 'net_health', 'web_workers', 'never_do_check'];
		// (restore_release_file and upgrade_preflight are not listed: a node
		// without them simply does not offer Restore signed copy, and a rollout
		// applies it as before.)
		if (!$node->hosts_site()) {
			$tab_words = array_values(array_diff($tab_words, ['site_log', 'site_log_count', 'log_table_tail', 'schema_probe', 'page_probe', 'mailbox_status']));
		}
		$tab_missing = AgentVocabulary::missing_words($node, $tab_words);
		if ($tab_missing) {
			echo '<div class="mt-2">' . AgentVocabulary::needs_newer_agent_html($node, $tab_missing) . '</div>';
		}
	}


	echo '</div>'; // end the node at a glance

	// A held Starter site whose backups were pruned: nothing of it is wanted,
	// and only a person removes it.
	$held_removal = (!$is_removed && JobCommandBuilder::held_removal_trial($node)) ?: null;
	if ($held_removal !== null) {
		echo '<div class="alert alert-warning"><div><strong>Ready to remove.</strong> Hosting for this site ended unpaid, '
			. 'its container is held stopped on its host, and its backups were pruned on '
			. htmlspecialchars(substr((string)$held_removal->get('htr_remove_ready_time'), 0, 10)) . '. It still takes a place on its host. '
			. 'Remove it with Permanently Delete Site in the menu above'
			. (($accepts = JobCommandBuilder::held_removal_accepted_date($held_removal)) !== '' && $accepts > gmdate('Y-m-d')
				? ' from ' . htmlspecialchars($accepts) . ', when its host has held it stopped for ' . JobCommandBuilder::HELD_SITE_MIN_DAYS . ' days' : '')
			. '; a payment that arrives first takes this away.</div></div>';
	}

	// A held Starter site whose payment came late is brought back by a person.
	if (!$is_removed && class_exists('HostedLateReturn') && Access::permits(10, $session)) {
		$late_provision = CustomerCloudProvision::latest_for_node($node->key);
		$late_trial = ($late_provision && $late_provision->is_container() && $late_provision->is_sold())
			? HostedTrial::for_provision($late_provision->key) : null;
		if ($late_trial && (string)$late_trial->get('htr_state') === HostedTrial::STATE_SHUTDOWN) {
			$late_why = HostedLateReturn::refusal($node);
			$late_open = HostedLateReturn::open_start_job($late_provision);
			$late_last = HostedLateReturn::last_start_job($late_provision);
			echo '<div class="alert alert-secondary"><div><strong>Hosting shut down.</strong> ';
			if ($late_open !== null) {
				echo 'Starting: its host was asked to start it (<a href="/admin/server_manager/job_detail?job_id=' . (int)$late_open['mjb_management_job_id']
					. '">job #' . (int)$late_open['mjb_management_job_id'] . '</a>). Its hosting is subscribed again once the host says it runs.</div></div>';
			} elseif ($late_why === '') {
				if ($late_last !== null && HostedLateReturn::start_outcome($late_provision) === false) {
					echo 'The last start did not take (<a href="/admin/server_manager/job_detail?job_id=' . (int)$late_last['mjb_management_job_id']
						. '">job #' . (int)$late_last['mjb_management_job_id'] . '</a>); it is still held. ';
				}
				echo 'A subscription pays for it again. Bring it back to start its container, set its hosting to subscribed '
					. 'and turn its backups and uptime checks on.</div>';
				echo '<form method="post" action="' . $base_url . '" style="margin:0" id="bring_back_form">'
					. '<input type="hidden" name="action" value="bring_back_hosted">' . SmAdminCsrf::field()
					. '<button type="button" class="btn btn-sm btn-primary mt-2" data-jy-confirm="'
					. htmlspecialchars('Bring this site back? Its container starts on its host and its hosting is subscribed again.', ENT_QUOTES)
					. '" data-jy-submit="bring_back_form">Bring back</button></form></div>';
			} else {
				echo 'Bring back is not offered: ' . htmlspecialchars($late_why) . '</div></div>';
			}
		}
	}

	// Install state banner (takes precedence over regular status)
	$install_state = $node->get('mgn_install_state');
	if ($install_state === 'installing' || $install_state === 'install_failed') {
		// A server this management node made installs itself from its first
		// boot (the site's run); the run says where it is, and a failed one
		// shows the end of the server's log.
		$install_provision = CustomerCloudProvision::latest_for_node((int)$node->key);
		$install_run = $install_provision ? SiteRolloutPayload::runOf($install_provision) : null;
		if ($install_state === 'installing') {
			echo '<div class="alert alert-info"><div><strong>Install in progress.</strong> ';
			echo $install_run
				? 'The server is installing itself from its first boot (run #' . (int)$install_run->key . ', '
					. htmlspecialchars((string)$install_run->get('sro_status')) . ').'
				: 'The server is being installed.';
			echo '</div></div>';
		} else {
			echo '<div class="alert alert-danger"><div><strong>Install failed.</strong> The last install attempt did not complete.';
			if ($install_run && trim((string)$install_run->get('sro_error')) !== '') {
				echo ' ' . htmlspecialchars(trim((string)$install_run->get('sro_error')));
			}
			if ($install_run && trim((string)$install_run->get('sro_failed_log')) !== '') {
				echo '<details class="mt-2"><summary>The end of the server\'s log</summary><pre class="small">'
					. htmlspecialchars((string)$install_run->get('sro_failed_log')) . '</pre></details>';
			}
			if ($install_run) {
				echo ' The server is left as it is: nobody holds its root password, so the provider\'s console opens it only after a password reset there, and the whole log is '
					. '/var/log/joinery-first-boot.log on it.';
			}
			echo '<div class="mt-2"><form method="post" class="svm-inline-form" id="retry_install_form">';
			echo '<input type="hidden" name="action" value="retry_install">';
			echo SmAdminCsrf::field();
			$retry_says = ($install_provision && $install_provision->is_container())
				? 'Retry runs the site\'s install again on its host. Continue?'
				: 'Retry installs the site again from a new first boot. The server is re-imaged, or deleted and made again '
					. 'where it cannot be re-imaged (it keeps its addresses where its provider can carry them to the new server, '
					. 'otherwise they change): everything on it is erased. Continue?';
			echo '<button type="button" class="btn btn-sm btn-warning" data-jy-confirm="'
				. htmlspecialchars($retry_says, ENT_QUOTES)
				. '" data-jy-submit="retry_install_form">Retry Install</button></form></div>';
			echo '</div></div>';
		}
	} elseif ($install_state === 'copy') {
		echo '<div class="alert alert-info"><div><strong>' . htmlspecialchars($node->install_state_label()) . '.</strong> '
			. 'This server holds a copy of another node\'s site. It is quiet: it serves no visitors, sends nothing and runs no scheduled task, '
			. 'and no backup, upgrade or uptime check runs against it. It is refreshed and discarded from the '
			. '<a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$node->get('mgn_copy_of_node_id')
			. '&tab=copy" class="alert-link">Copy tab of the site it copies</a>.</div></div>';
	} elseif ($install_state === 'switching') {
		echo '<div class="alert alert-warning"><div><strong>' . htmlspecialchars($node->install_state_label()) . '.</strong> '
			. 'This site is frozen while it moves to its copy. Visitors see a maintenance page until the switch-over finishes or is undone.</div></div>';
	} elseif ($install_state === 'retired') {
		echo '<div class="alert alert-secondary"><div><strong>' . htmlspecialchars($node->install_state_label()) . '.</strong> '
			. (trim((string)$node->get('mgn_container_name')) !== ''
				? 'This is the old container of a site that has moved. Its host keeps it stopped, with its data, for the way back. '
					. 'Permanently Delete Site removes the container and its data from its host; Remove Permanently then takes it off the dashboard.'
				: 'This is the old server of a site that has moved. It is kept, quiet, for the way back. Removing it from the dashboard '
					. 'does not delete the server; delete that at its provider.')
			. '</div></div>';
	} elseif ($install_state === 'held') {
		// Stopped on purpose on its host (multi_tenant_docker_hosts WP7). Who,
		// when and why come from the job that asked; it is started again from
		// the host's own page, whose agent holds it.
		$held_host = null;
		if ((int)$node->get('mgn_mgh_managed_host_id')) {
			try {
				$held_host = (new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE))->host_node();
			} catch (Exception $e) {
				$held_host = null;
			}
		}
		$held_words = $held_host ? ManagementJob::hold_words((int)$held_host->key, trim((string)$node->get('mgn_container_name'))) : '';
		echo '<div class="alert alert-secondary"><div><strong>' . htmlspecialchars($node->install_state_label()) . '.</strong> '
			. 'This site\'s container is stopped on its server, on purpose, and stays stopped through reboots until it is started again. '
			. 'Its data is kept. Nothing watches, backs up or upgrades it meanwhile, and no incident is raised for it.'
			. ($held_words !== '' ? ' ' . htmlspecialchars($held_words) : '')
			. ($held_host
				? ' Start it from <a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$held_host->key . '" class="alert-link">'
					. htmlspecialchars((string)$held_host->get('mgn_name')) . '</a>, under Site containers.'
				: '')
			. '</div></div>';
	}


	// ── What needs a person, right under the header ──
	$monitor_health = NodeMonitorHealth::evaluate($node);
	if ($monitor_health['is_problem']) {
		echo '<div class="alert alert-warning" role="alert"><div>';
		echo '<strong>' . htmlspecialchars($monitor_health['label']) . ':</strong> ';
		echo htmlspecialchars($monitor_health['detail']);
		echo ' <a href="' . $base_url . '&tab=overview&edit=1#connectionSettings">Fix in settings</a>';
		echo '</div></div>';
	}
	// The same rule as the header line: incidents a person still owes something.
	$node_incidents = IncidentRecord::needs_you_counts((int)$node->key);
	if ($node_incidents['needs_you'] > 0) {
		$n = $node_incidents['needs_you'];
		echo '<div class="alert ' . ($node_incidents['critical'] > 0 ? 'alert-danger' : 'alert-warning') . '"><div><strong>'
			. $n . ' incident' . ($n === 1 ? ' needs' : 's need') . ' you'
			. ($node_incidents['active'] > 0 ? ', ' . $node_incidents['active'] . ' still happening' : '') . '.</strong> '
			. '<a href="#node-incidents" class="alert-link">See Incidents below</a>.</div></div>';
	}

	// ── Status and Details rows ──
	// Below the gauges the page is two lists of one-line rows. Status holds what
	// can need a person (services, certificates, the machine, the agent, security,
	// incidents); Details holds reference and configuration. Each row says its
	// finding in one line and opens to the full account; a row with a problem
	// (tone 'bad') opens by itself. Tones: ok, warn, bad, info (neutral).
	$status_rows = array();
	$detail_rows = array();
	$tone_rank = array('ok' => 0, 'info' => 0, 'warn' => 1, 'bad' => 2);
	$worse = function ($a, $b) use ($tone_rank) { return $tone_rank[$b] > $tone_rank[$a] ? $b : $a; };
	$render_rows = function (array $rows) {
		$dot = array('ok' => 'svm-dot-success', 'warn' => 'svm-dot-warning', 'bad' => 'svm-dot-danger', 'info' => 'svm-dot-secondary');
		echo '<div class="svm-status">';
		foreach ($rows as $r) {
			$id = !empty($r['id']) ? ' id="' . htmlspecialchars($r['id']) . '"' : '';
			$head = '<span class="svm-dot ' . $dot[$r['tone']] . '"></span>'
				. '<span class="svm-status-title">' . htmlspecialchars($r['title']) . '</span>'
				. '<span class="svm-status-summary">' . $r['summary'] . '</span>';
			if (trim((string)$r['body']) === '') {
				echo '<div class="svm-status-row svm-status-flat"' . $id . '><div class="svm-status-head">' . $head . '</div></div>';
				continue;
			}
			$open = $r['open'] ?? ($r['tone'] === 'bad');
			echo '<details class="svm-status-row"' . $id . ($open ? ' open' : '') . '>'
				. '<summary class="svm-status-head">' . $head . '</summary>'
				. '<div class="svm-status-body">' . $r['body'] . '</div></details>';
		}
		echo '</div>';
	};

	if ($hr && is_array($hr['os']) && $hr['os']['version'] !== 'unknown') {
		$os = $hr['os'];
		$os_offered = !in_array($os['release_upgrade']['offered'], array('none', 'unknown'), true) ? $os['release_upgrade']['offered'] : '';
		// The kernel beside the release: a site container reports its image's
		// Ubuntu, and the kernel under it is its host's, which may be older.
		$os_kernel = '';
		if (($os['kernel'] ?? 'unknown') !== 'unknown') {
			$os_kernel = ' · kernel ' . $os['kernel'] . (($os['container'] ?? null) === true ? ' (its host\'s: this is a container)' : '');
		}
		$detail_rows[] = array('title' => 'Operating system', 'tone' => 'info',
			'summary' => htmlspecialchars(ucfirst($os['id']) . ' ' . $os['version'] . ($os_offered !== '' ? ' · ' . $os_offered . ' offered' : '')
				. $os_kernel),
			'body' => '');
	}

	// ── Health at a glance ──
	// Bars for everything that is a share of a capacity, coloured by one rule
	// (green under 75%, amber 75-90%, red over 90%; the marks on each bar sit at
	// 75% and 90%), and one plain sentence per service. Figures come from the
	// host report where the node sent one (bytes, the node's own free space),
	// else from the status check.
	$gauge_class = function ($pct) {
		return $pct > 90 ? 'bg-danger' : ($pct >= 75 ? 'bg-warning' : 'bg-success');
	};
	$gauge = function ($label, $pct, $class, $big, $line, $extra = '') {
		echo '<div><div class="border rounded p-3 h-100">';
		echo '<div class="d-flex justify-content-between align-items-baseline gap-2">'
			. '<span class="text-muted small text-uppercase">' . $label . '</span>'
			. '<span class="fs-5 fw-semibold">' . $big . '</span></div>';
		if ($pct !== null) {
			echo '<div class="svm-gauge mt-2" title="Green under 75%, amber 75 to 90%, red over 90%">'
				. '<div class="svm-gauge-fill ' . $class . '" style="--svm-pct:' . max(0, min(100, (int)$pct)) . '%"></div></div>';
		}
		echo '<div class="text-muted small mt-2">' . $line . '</div>' . $extra;
		echo '</div></div>';
	};
	$size = function ($bytes) { return htmlspecialchars(JobResultProcessor::format_size((int)$bytes)); };
	$have = function ($g) { return is_array($g) && is_int($g['used_bytes'] ?? null) && is_int($g['total_bytes'] ?? null); };
	// A site container's own figures from its server's host report (host_report
	// 1.7): memory in use against its limit and its peak since it started, CPU
	// and bytes sent since the report before, the disk its volumes hold, and how
	// many times the kernel killed a process in it for memory, amber above zero.
	$site_figures = function ($c) use ($size, $hr_when) {
		if (!is_array($c) || !isset($c['memory'])) { return ''; }
		$m = $c['memory'];
		$parts = [];
		if (is_int($m['used_bytes'])) {
			$limit = $m['limit_bytes'] === 'none' ? 'no limit' : (is_int($m['limit_bytes']) ? $size($m['limit_bytes']) . ' limit' : 'limit unknown');
			$parts[] = 'Memory ' . $size($m['used_bytes']) . ' (' . $limit . ')';
		}
		if (is_int($m['peak_bytes'])) {
			$parts[] = 'peak ' . $size($m['peak_bytes']) . (is_int($c['started_at']) ? ' since it started ' . htmlspecialchars($hr_when($c['started_at'])) : '');
		}
		$since = $c['since_last'] ?? null;
		if (is_array($since)) {
			$mins = max(1, (int)round($since['seconds'] / 60));
			$parts[] = 'CPU ' . round($since['cpu_millicores'] / 10, 1) . '% of a core and ' . $size($since['net_tx_bytes'])
				. ' sent over the last ' . ($mins >= 120 ? round($mins / 60) . ' hours' : $mins . ' min');
		} else {
			$parts[] = 'CPU and traffic arrive with the next report';
		}
		if (is_int($c['disk_bytes'])) {
			$parts[] = 'Disk ' . $size($c['disk_bytes']);
		}
		if (is_int($c['pids']['current'] ?? null)) {
			$parts[] = (int)$c['pids']['current'] . ' processes' . (is_int($c['pids']['limit']) ? ' of ' . (int)$c['pids']['limit'] : '');
		}
		$html = '<div class="small text-muted">' . implode(' · ', $parts) . '</div>';
		if (is_int($m['oom_kills']) && $m['oom_kills'] > 0) {
			$html .= '<div class="mt-1"><span class="badge bg-warning" title="Times the kernel killed a process in this site for running out of memory, since it started">'
				. (int)$m['oom_kills'] . ' killed for memory</span></div>';
		}
		// Its outbound limits (host_report 1.11): connections opened past the
		// rate or the cap, and UDP, dropped. Real use never meets them, so any
		// drop is worth a look: it is how scanning and flooding show.
		$dropped = $since['outbound_dropped'] ?? null;
		if (is_int($dropped) && $dropped > 0) {
			$html .= '<div class="mt-1"><span class="badge bg-warning" title="Packets this site sent past its outbound limits (new connections a second, connections open at once, any UDP), dropped on its server. Real use never meets them.">'
				. $dropped . ' outbound packets dropped since the last report</span></div>';
		} elseif (($c['outbound_dropped'] ?? null) === 'none' && ($c['state'] ?? '') === 'running') {
			$html .= '<div class="small text-muted mt-1">Not under the outbound limits</div>';
		}
		return $html;
	};

	if ($status_data || $hr) {
		$page->begin_box(['title' => 'Health']);
		echo '<div class="svm-grid">';

		// Disk: free space is the node's own avail, not total minus used (the
		// root reserve is exactly what is not there when a disk fills).
		if ($hr && $have($hr['disk']) && $hr['disk']['total_bytes'] > 0) {
			$d = $hr['disk'];
			$pct = (int)round($d['used_bytes'] * 100 / $d['total_bytes']);
			$free = is_int($d['avail_bytes']) ? $d['avail_bytes'] : $d['total_bytes'] - $d['used_bytes'];
			$class = ($free < $d['total_bytes'] * 0.10) ? 'bg-danger' : $gauge_class($pct);
			$extra = '';
			// Beside a bare-metal server's data root (disk_pool.root_keeps_bytes,
			// host_report 1.56) this disk holds the system and the code, and the data
			// root's file, which grows until this disk has that much left: a full bar
			// is how it is meant to end. Its colour is the agent's disk_headroom rule
			// for it (red under 1 GiB free) and no share.
			$hr_dp = $hr['disk_pool'] ?? null;
			$root_keeps = is_array($hr_dp) ? (int)($hr_dp['root_keeps_bytes'] ?? 0) : 0;
			if ($root_keeps > 0) {
				$class = ($free < 1073741824) ? 'bg-danger' : ($free < 2 * 1073741824 ? 'bg-warning' : 'bg-success');
				$extra .= '<div class="small text-muted mt-2">Used includes the data root. This disk is kept ' . $size($root_keeps)
					. ' free for the system; it needs attention under 1 GB.</div>';
			}
			if (is_int($d['inodes_used_pct'])) {
				$extra .= '<div class="small mt-2 ' . ($d['inodes_used_pct'] >= 90 ? 'text-danger' : 'text-muted') . '">Inodes: '
					. (int)$d['inodes_used_pct'] . '% used</div>';
			}
			$gauge('Disk', $pct, $class, $pct . '%', $size($d['used_bytes']) . ' of ' . $size($d['total_bytes']) . ' used · <strong>' . $size($free) . ' free</strong>', $extra);
		} elseif (isset($status_data['disk_usage_percent'])) {
			$pct = (int)$status_data['disk_usage_percent'];
			$line = !empty($status_data['disk_total'])
				? htmlspecialchars($status_data['disk_used'] . ' of ' . $status_data['disk_total'] . ' used · ' . ($status_data['disk_available'] ?? '?') . ' free') : '';
			$gauge('Disk', $pct, $gauge_class($pct), $pct . '%', $line);
		}
		// The host's data root (host_report 1.17; a Docker host's disk pool):
		// /srv/joinery on a filesystem of its own, which the root disk above
		// never shows filling.
		$dp = $hr['disk_pool'] ?? null;
		// The data root's own script (host_report 1.23): the copy a run starts
		// beside this release's, and a service that keeps data there with no
		// drop-in ordering it after the data root (it could start before the
		// data root is mounted and write to the root disk beneath it).
		$drs = $hr['data_root_script'] ?? null;
		$drs_extra = '';
		if (is_array($drs)) {
			if ($drs['installed_version'] !== 'none' && $drs['release_version'] !== 'unknown' && $drs['installed_version'] !== $drs['release_version']) {
				$drs_extra .= '<div class="small text-muted mt-2">Data root script ' . $hr_str($drs['release_version'])
					. ' · the copy a run starts: ' . $hr_str($drs['installed_version']) . '</div>';
				$drs_extra .= '<div class="small text-warning">The copy a run starts is not this release\'s; the host timer brings it up to date once no run is recorded.</div>';
			}
			$unordered = [];
			foreach ($drs['consumers'] as $cu) {
				if ($cu['installed'] && !$cu['drop_in']) { $unordered[] = $cu['unit']; }
			}
			if ($unordered) {
				$drs_extra .= '<div class="small text-danger">Not ordered after the data root: ' . $hr_str(implode(', ', $unordered))
					. '. It could start before the data root is mounted; the host timer writes its drop-in.</div>';
			}
			// How the data root's own mount point stands underneath it
			// (host_report 1.61). Locked says nothing; the rest say what
			// could be written to the root disk while the data root is down.
			$drs_mp = array(
				'mode-only'   => array('text-warning', 'When the host timer looked at this boot, the folder underneath the data root was closed to ordinary users but not locked: its filesystem would not take the lock, so a command run as root could still write to the root disk there while the data root is down.'),
				'holds-files' => array('text-danger', 'When the host timer looked at this boot, the folder underneath the data root held files, written to the root disk while the data root was not mounted. They are hidden while it is mounted, and the folder is not locked. Once they are moved away, the next boot locks it; this line stays until then.'),
				'failed'      => array('text-danger', 'When the host timer looked at this boot, the folder underneath the data root could not be locked, so a service that starts before the data root is mounted could write to the root disk there. It tries again every minute, and this line goes once it is locked.'),
				'unreachable' => array('text-warning', 'When the host timer looked at this boot, the folder underneath the data root could not be reached to check whether it is locked. It tries again every minute.'),
			);
			if (isset($drs_mp[$drs['mountpoint'] ?? ''])) {
				$drs_extra .= '<div class="small ' . $drs_mp[$drs['mountpoint']][0] . ' mt-1">' . $drs_mp[$drs['mountpoint']][1] . '</div>';
			}
			if ($drs['consumers']) {
				$drs_extra .= '<details class="small mt-1"><summary class="text-muted" style="cursor:pointer;">Services kept on the data root</summary><ul class="mb-0">';
				foreach ($drs['consumers'] as $cu) {
					$drs_extra .= '<li>' . $hr_str($cu['unit']) . ': ' . ($cu['installed'] ? 'installed' : 'not installed here')
						. ', ' . ($cu['drop_in'] ? 'ordered after the data root' : 'no drop-in') . '</li>';
				}
				$drs_extra .= '</ul></details>';
			}
		}
		if (is_array($dp) && is_int($dp['total_bytes']) && $dp['total_bytes'] > 0 && is_int($dp['used_bytes'])) {
			$pct = (int)round($dp['used_bytes'] * 100 / $dp['total_bytes']);
			$free = is_int($dp['avail_bytes']) ? $dp['avail_bytes'] : $dp['total_bytes'] - $dp['used_bytes'];
			// The agent's rule for a data root: red under 10% free, or under 5 GiB, or
			// on one smaller than 20 GiB under a quarter of its size.
			$class = ($free < $dp['total_bytes'] * 0.10 || $free < min(5 * 1073741824, $dp['total_bytes'] / 4)) ? 'bg-danger' : $gauge_class($pct);
			$gauge('Data root', $pct, $class, $pct . '%', $size($dp['used_bytes']) . ' of ' . $size($dp['total_bytes']) . ' used · <strong>' . $size($free) . ' free</strong>'
				. ($dp['prjquota'] ? '' : ' · <span class="text-danger">project quotas are off: no site\'s allowance holds</span>'), $drs_extra);
		} elseif ($dp === 'not_mounted' && is_array($hr['data_root_stopped'] ?? null)) {
			// Stopped by hand (joinery_data_root.sh stop): deliberate, and says so.
			$drstop = $hr['data_root_stopped'];
			$gauge('Data root', null, '', '<span class="text-warning fs-6">stopped by hand</span>',
				'Stopped at ' . $hr_str($drstop['at']) . ' UTC' . ($drstop['services'] ? ', with ' . $hr_str(implode(', ', $drstop['services'])) : '')
				. '. Everything kept on it is down until <code>joinery_data_root.sh start</code> on the host starts it again; a boot starts it too.', $drs_extra);
		} elseif ($dp === 'not_mounted') {
			// Declared and down: nothing that keeps data starts until it is back.
			$gauge('Data root', null, '', '<span class="text-danger fs-6">not mounted</span>',
				'This host has a data root, and it is not mounted: the services that keep data wait for it. <code>joinery_data_root.sh status</code> on the host says why.', $drs_extra);
		} elseif ($dp === 'none' && (string)$node->get('mgn_container_name') === ''
			&& JobCommandBuilder::has_primitive($node, 'data_root_migrate')) {
			// A host installed before the data root (one_data_root WP4): its data
			// moves there with one job. A site container never: its data is its
			// volumes, which move with its host.
			$gauge('Data root', null, '', '<span class="text-muted fs-6">none</span>',
				'This host keeps its data on the root disk.',
				'<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
				. ' data-jy-confirm="Move this host\'s data onto a data root, /srv/joinery? Its sites, database and mail stop for as long as one copy of the data takes, then start again. A move that does not finish puts everything back. The copies from before stay on the host until it has rebooted with the data root working, so reboot it afterwards." data-jy-submit="data_root_migrate_form">'
				. 'Move its data onto the data root</button></div>');
		}

		// Memory
		if ($hr && $have($hr['memory']) && $hr['memory']['total_bytes'] > 0) {
			$m = $hr['memory'];
			$pct = (int)round($m['used_bytes'] * 100 / $m['total_bytes']);
			$gauge('Memory', $pct, $gauge_class($pct), $pct . '%', $size($m['used_bytes']) . ' of ' . $size($m['total_bytes']) . ' used');
		} elseif (isset($status_data['memory_used_mb'], $status_data['memory_total_mb']) && $status_data['memory_total_mb'] > 0) {
			$pct = (int)round($status_data['memory_used_mb'] * 100 / $status_data['memory_total_mb']);
			$gauge('Memory', $pct, $gauge_class($pct), $pct . '%', (int)$status_data['memory_used_mb'] . ' of ' . (int)$status_data['memory_total_mb'] . ' MB used');
		}

		// Swap
		$sw_used = null; $sw_total = null;
		if ($hr && $have($hr['swap'])) {
			$sw_used = $hr['swap']['used_bytes']; $sw_total = $hr['swap']['total_bytes'];
		} elseif (isset($status_data['swap_total_mb'])) {
			$sw_used = (int)($status_data['swap_used_mb'] ?? 0) * 1048576; $sw_total = (int)$status_data['swap_total_mb'] * 1048576;
		}
		if ($sw_total !== null) {
			if ($sw_total > 0) {
				$pct = (int)round($sw_used * 100 / $sw_total);
				$gauge('Swap', $pct, $gauge_class($pct), $pct . '%', $size($sw_used) . ' of ' . $size($sw_total) . ' used');
			} else {
				$gauge('Swap', null, '', '<span class="text-muted fs-6">none</span>', 'This machine has no swap.');
			}
		}

		// Load, read against the processors that share it.
		if (isset($status_data['load_1m'])) {
			$l1 = (float)$status_data['load_1m'];
			$loads = htmlspecialchars(($status_data['load_1m'] ?? '-') . ' · ' . ($status_data['load_5m'] ?? '-') . ' · ' . ($status_data['load_15m'] ?? '-'))
				. ' <span class="text-muted">(1, 5, 15 min)</span>';
			$cpus = ($hr && is_int($hr['cpus'] ?? null) && $hr['cpus'] > 0) ? $hr['cpus'] : null;
			if ($cpus) {
				$pct = (int)round($l1 * 100 / $cpus);
				$gauge('Load', $pct, $gauge_class($pct), $pct . '%', $loads . '<br>on ' . $cpus . ' processor' . ($cpus === 1 ? '' : 's'));
			} else {
				$gauge('Load', null, '', htmlspecialchars((string)$status_data['load_1m']), $loads
					. '<br>Its processor count arrives with the node\'s next release, and with it a bar.');
			}
		}
		// A site on a shared server: its own line from the server's host report,
		// since a container's own figures cannot see its limit's kills or its disk.
		$cname = trim((string)$node->get('mgn_container_name'));
		$on_host = null;
		$host_node = null;
		if ($cname !== '' && (int)$node->get('mgn_mgh_managed_host_id')) {
			try {
				$host_node = (new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE))->host_node();
			} catch (Exception $e) {
				$host_node = null;
			}
			if ($host_node && (int)$host_node->key !== (int)$node->key) {
				$host_hr = json_decode((string)$host_node->get('mgn_last_host_report'), true);
				$host_hr = is_array($host_hr) ? JobResultProcessor::sanitise_host_report($host_hr) : null;
				foreach ((is_array($host_hr['containers'] ?? null) ? $host_hr['containers'] : []) as $c) {
					if ($c['name'] === $cname) { $on_host = $c; break; }
				}
			}
		}
		if ($on_host && isset($on_host['memory'])) {
			$m = $on_host['memory'];
			$pct = (is_int($m['used_bytes']) && is_int($m['limit_bytes']) && $m['limit_bytes'] > 0)
				? (int)round($m['used_bytes'] * 100 / $m['limit_bytes']) : null;
			$big = is_int($m['used_bytes']) ? $size($m['used_bytes']) : 'unknown';
			$gauge('On its server', $pct, $pct === null ? '' : $gauge_class($pct), $big, $site_figures($on_host)
				. '<div class="small text-muted mt-1">From <a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$host_node->key . '">'
				. htmlspecialchars((string)$host_node->get('mgn_name')) . '</a>\'s report.</div>');
		}
		// The machine's outbound transfer this month, as its provider counts it
		// (MachineTransferWatch, once a day). Shared by every site on the server.
		$mtr = (int)$node->get('mgn_mtr_machine_transfer_id') ? new MachineTransfer((int)$node->get('mgn_mtr_machine_transfer_id'), TRUE) : null;
		if ($mtr && $mtr->key) {
			$quota = (float)$mtr->get('mtr_quota_gb');
			$current = (string)$mtr->get('mtr_period') === gmdate('Y-m');
			$used_gb = $current ? $mtr->used_gb() : 0.0;
			$pct = ($current && $quota > 0) ? (int)round($used_gb * 100 / $quota) : null;
			$sharing = (int)(new MultiManagedNode(array('mgn_mtr_machine_transfer_id' => (int)$mtr->key, 'deleted' => false)))->count_all();
			$line = $current
				? 'of ' . number_format($quota) . ' GB this month, as ' . htmlspecialchars(ucfirst((string)$mtr->get('mtr_provider')))
					. ' counts it, on <span title="' . htmlspecialchars($mtr->get('mtr_provider') . ' ' . $mtr->get('mtr_instance_id')) . '">'
					. htmlspecialchars((string)$mtr->get('mtr_label')) . '</span>'
					. ($sharing > 1 ? ', shared by the ' . $sharing . ' nodes on it' : '')
				: 'Not read yet this month.';
			$line .= '<br>Read ' . htmlspecialchars(LibraryFunctions::time_ago((string)$mtr->get('mtr_read_time'), $session->get_timezone()))
				. '. Same-data-center IPv6 is free and not counted.';
			$extra = trim((string)$mtr->get('mtr_error')) !== ''
				? '<div class="small text-danger mt-1">The last read failed: ' . htmlspecialchars((string)$mtr->get('mtr_error')) . '</div>' : '';
			$big = $current ? htmlspecialchars(number_format($used_gb, $used_gb >= 100 ? 0 : 1)) . ' GB' : '—';
			$gauge('Transfer', $pct, $pct === null ? '' : $gauge_class($pct), $big, $line, $extra);
		}
		// PHP's workers: how many requests PHP works on at once, and where the
		// figure came from (host_report 1.39, specs/php_fpm_sizing_bare_metal.md
		// WP5). Ubuntu's packaged 5 is named: nothing sized it to this machine.
		$pw = ($hr && is_array($hr['php_workers'] ?? null)) ? $hr['php_workers'] : null;
		if ($pw && is_int($pw['max_children'])) {
			$n = $pw['max_children'];
			if ($pw['source'] === 'plan' && is_int($pw['budget_mb'])) {
				$from = array('MemTotal' => 'the machine\'s memory', 'cgroup_limit' => 'its memory limit', '--ram-mb' => 'a stated budget');
				$line = 'at once, sized from ' . number_format($pw['budget_mb']) . ' MB (' . ($from[$pw['plan_source']] ?? 'its memory')
					. (is_int($pw['reserve_mb']) && $pw['reserve_mb'] > 0 ? ', less ' . number_format($pw['reserve_mb']) . ' MB kept for the host' : '')
					. ')' . ($pw['cpus'] !== 'unknown' ? ' and ' . htmlspecialchars($pw['cpus']) . ' CPU' . ($pw['cpus'] === '1' ? '' : 's') : '');
			} elseif ($pw['source'] === 'plan') {
				$line = 'at once, sized to this machine';
			} elseif ($pw['source'] === 'overridden') {
				$line = '<span class="text-warning">at once: a pool file on the machine sets this over the figure sized for it.</span>';
			} elseif (trim((string)$node->get('mgn_container_name')) !== '') {
				// A container is sized at its start from its memory limit; one with
				// none keeps PHP's packaged pool, and housekeeping never sizes it.
				$line = '<span class="text-warning">at once: PHP\'s packaged figure.</span> A site container is sized from its memory limit; give it one (Change a site\'s limits on its host) and it is sized at its next start.';
			} else {
				$line = '<span class="text-warning">at once: PHP\'s packaged figure, not sized to this machine.</span> Host housekeeping sizes it on its next run.';
			}
			$extra = '';
			if (is_int($pw['non_site_rss_mb']) && is_int($pw['reserve_mb']) && $pw['reserve_mb'] > 0) {
				$over = $pw['non_site_rss_mb'] > $pw['reserve_mb'];
				$extra .= '<div class="small mt-1 ' . ($over ? 'text-warning' : 'text-muted') . '">The rest of the machine holds '
					. number_format($pw['non_site_rss_mb']) . ' MB of the ' . number_format($pw['reserve_mb']) . ' MB kept for it'
					. ($over ? ': more than its reserve.' : '.') . '</div>';
			}
			if (is_array($pw['pg_pending_restart']) && $pw['pg_pending_restart']) {
				$extra .= '<div class="small text-warning mt-1">PostgreSQL restart pending: '
					. htmlspecialchars(implode(', ', $pw['pg_pending_restart'])) . ' changed and apply at its next restart.</div>';
			}
			// How PHP is sized is configuration: under Details.
			$detail_rows[] = array('title' => 'PHP workers', 'tone' => 'info',
				'summary' => (int)$n . ' requests at once' . ($pw['source'] === 'plan' ? ', sized to this machine' : ''),
				'body' => '<div class="small">' . (int)$n . ' ' . $line . '</div>' . $extra);
		}
		echo '</div>';

		// When these figures were read. (Bar colours: green under 75%, amber 75
		// to 90%, red over 90%, and a disk under 10% free is red; the tooltip on
		// each bar says so.)
		$read_bits = array();
		if ($last_check) {
			$read_bits[] = 'status check ' . LibraryFunctions::time_ago($last_check, $session->get_timezone());
		}
		if ($hr && $host_report_time !== '') {
			$read_bits[] = 'host report ' . LibraryFunctions::time_ago($host_report_time, $session->get_timezone());
		}
		if ($read_bits) {
			echo '<div class="small text-muted mt-2">Read from the ' . htmlspecialchars(implode(' and the ', $read_bits)) . '.</div>';
		}
		$page->end_box();

		// Services: running or not, one word each.
		$svc_names = array('apache2' => 'Web server', 'php-fpm' => 'PHP', 'postgresql' => 'Database',
			'cron' => 'Scheduled tasks', 'fail2ban' => 'fail2ban');
		// Running or not, as systemd says. Whether a service also answers is the
		// node's own business: its service_health recipe restarts one that does
		// not and opens a case if that fails, so it reaches this page as a case.
		$svc_status = function ($state) {
			if ($state === 'active')                          { return array('Running', 'success'); }
			if ($state === 'failed' || $state === 'inactive') { return array('Not running', 'danger'); }
			if ($state === 'absent')                          { return array('Not on this machine', 'secondary'); }
			return array('Unknown', 'secondary');
		};
		$units_known = $hr && count(array_filter($hr['expected_units'], function ($st) { return $st !== 'unknown'; })) > 0;
		// A quiet site (a dormant copy, a frozen source) runs none of its
		// scheduled tasks, and the last-run time in its database is whatever
		// was there before it went quiet: on a copy, its source's, from before
		// its backup. Neither may read as this machine's tasks running.
		$site_quiet = in_array(trim((string)$node->get('mgn_install_state')), array('copy', 'switching'), true);
		$tasks_held = '<div class="small text-muted">site tasks held while the site is quiet</div>';
		// When the site's tasks last ran, said only as far as it was measured:
		// the time comes from the last status check, so it is told against
		// that check ("ran 1 minute before the last status check"), never
		// against now, where it would age by the hour between checks. More
		// than twenty minutes before the check is late.
		$tasks_ran = function () use ($status_data, $last_check) {
			// The reading's own measurement time where the status carries one.
			$meta = JobResultProcessor::status_meta($status_data);
			$measured = (string)($meta['cron_last_run']['m'] ?? $last_check);
			if (empty($status_data['cron_last_run']) || $measured === '') { return array('', true); }
			$ran = strtotime($status_data['cron_last_run'] . ' UTC');
			$at = strtotime($measured . ' UTC');
			if (!$ran || !$at) { return array('', true); }
			$gap = max(0, $at - $ran);
			if ($gap < 60) {
				$words = 'less than a minute';
			} elseif ($gap < 3600) {
				$n = intdiv($gap, 60); $words = $n . ' minute' . ($n === 1 ? '' : 's');
			} elseif ($gap < 86400) {
				$n = intdiv($gap, 3600); $words = $n . ' hour' . ($n === 1 ? '' : 's');
			} else {
				$n = intdiv($gap, 86400); $words = $n . ' day' . ($n === 1 ? '' : 's');
			}
			return array('site tasks ran ' . $words . ' before the last status check', $gap < 1200);
		};
		$svc_body = null;
		$mg = null;           // the mail apps gateway's report, where it is installed
		$mg_silent = array();
		$containers = null;   // a Docker host's site containers
		$svc_kind = '';
		if ($hr && !$units_known && trim((string)$node->get('mgn_container_name')) !== '') {
			// A site in a container: its agent sees the container, not the
			// host's services, which the host's own agent reports.
			ob_start();
			$svc_kind = 'container';
			echo '<div>This site runs in a container. The machine\'s services are reported by its host\'s own agent';
			$svc_host = null;
			if ((int)$node->get('mgn_mgh_managed_host_id') > 0 && class_exists('ManagedHost')) {
				$mh = new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE);
				$svc_host = $mh->key ? $mh->host_node() : null;
			}
			echo $svc_host
				? ': <a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$svc_host->key . '">' . htmlspecialchars((string)$svc_host->get('mgn_name')) . ' (node #' . (int)$svc_host->key . ')</a>.</div>'
				: '.</div>';
			if (!empty($status_data['postgres_status'])) {
				$pg_ok = $status_data['postgres_status'] === 'accepting connections';
				echo '<div class="mt-2">Database <span class="badge bg-' . ($pg_ok ? 'success' : 'danger') . '">' . ($pg_ok ? 'Running' : 'Not running') . '</span></div>';
			}
			if ($site_quiet) {
				echo $tasks_held;
			} else {
				list($ran_words, $ran_ok) = $tasks_ran();
				if ($ran_words !== '') {
					echo '<div class="mt-1 small ' . ($ran_ok ? 'text-muted' : 'text-warning') . '">' . htmlspecialchars(ucfirst($ran_words)) . '</div>';
				}
			}
			$svc_body = ob_get_clean();
		} elseif ($hr) {
			$can_restart = JobCommandBuilder::has_primitive($node, 'restart_unit');
			ob_start();
			$svc_kind = 'units';
			echo '<table class="table table-sm mb-0 align-middle"><tbody>';
			foreach ($hr['expected_units'] as $unit => $state) {
				list($text, $cls) = $svc_status($state);
				$note = '';
				if ($unit === 'cron' && $site_quiet) {
					$note = $tasks_held;
				} elseif ($unit === 'cron') {
					list($ran_words, $ran_ok) = $tasks_ran();
					if ($ran_words !== '') {
						$note = '<div class="small ' . ($ran_ok ? 'text-muted' : 'text-warning') . '">' . htmlspecialchars($ran_words) . '</div>';
					}
				}
				if ($unit === 'postgresql' && !empty($status_data['current_db'])) {
					$note = '<div class="small text-muted">database <code>' . htmlspecialchars($status_data['current_db']) . '</code></div>';
				}
				echo '<tr><td>' . htmlspecialchars($svc_names[$unit] ?? $unit) . ' <span class="text-muted small">' . $hr_str($unit) . '</span></td>';
				echo '<td><span class="badge bg-' . $cls . '">' . htmlspecialchars($text) . '</span>' . $note . '</td><td class="text-end">';
				if ($can_restart && !in_array($state, array('absent', 'unknown'), true) && array_key_exists($unit, JobCommandBuilder::RESTART_UNIT_UNITS)) {
					$form_id = 'nodeActionRestartUnit_' . $unit;
					$confirm = 'Restart ' . JobCommandBuilder::RESTART_UNIT_UNITS[$unit] . ' on this machine now? '
						. 'Connections it holds are dropped; nothing stored is lost.';
					echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Restart</button>';
					echo '<form id="' . $hr_str($form_id) . '" method="post" action="'
						. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
						. '<input type="hidden" name="action" value="restart_unit">'
						. '<input type="hidden" name="unit" value="' . $hr_str($unit) . '">'
						. SmAdminCsrf::field() . '</form>';
				}
				echo '</td></tr>';
			}
			// The mail plugin's root helpers (host_report 1.63), where the
			// machine has any: what is installed, and one that is not root's
			// alone, which the web user could then rewrite and run as root.
			$mh = $hr['mail_helpers'] ?? null;
			if (is_array($mh)) {
				$mh_bits = array();
				$mh_loose = array();
				$mh_unversioned = false;
				foreach ($mh['helpers'] as $mh_h) {
					if (!$mh_h['present']) {
						continue;
					}
					if (!$mh_h['root_only']) {
						// The node does not open a helper that is not root's alone.
						$mh_loose[] = $mh_h['name'];
						$mh_bits[] = $mh_h['name'] . ' (not read)';
					} elseif ($mh_h['version'] === 'unreadable') {
						$mh_unversioned = true;
						$mh_bits[] = $mh_h['name'] . ' (no version on it)';
					} else {
						$mh_bits[] = $mh_h['name'] . ' ' . $mh_h['version'];
					}
				}
				$mh_rules = array_keys(array_filter(array('the relay rule' => $mh['sudoers']['relay'], 'the signing key rule' => $mh['sudoers']['dkim_add'])));
				list($text, $cls) = $mh_loose ? array('Not root\'s alone', 'danger') : ($mh_bits ? array('Installed', 'success') : array('Rule without a helper', 'warning'));
				echo '<tr><td>Mail helpers <span class="text-muted small">run as root for the site\'s mail</span></td>';
				echo '<td><span class="badge bg-' . $cls . '">' . htmlspecialchars($text) . '</span>'
					. '<div class="small text-muted">' . htmlspecialchars(($mh_bits ? implode(', ', $mh_bits) : 'no helper installed')
						. '; sudo rule: ' . ($mh_rules ? implode(' and ', $mh_rules) : 'none')
						. ($mh_loose ? '. ' . implode(', ', $mh_loose) . ' can be changed by a user other than root (it, or the folder it is in), and the web user may run it as root: run the mail setup again' : '')
						. ($mh_unversioned ? '. A helper with no version was installed by an older mail setup; the next mail setup run replaces it' : ''))
					. '</div></td><td></td></tr>';
			}
			// What an older version of the platform left on the machine
			// (host_report 1.64): a row only where something is still there.
			$lo = $hr['installed_leftovers'] ?? null;
			if (is_array($lo)) {
				$lo_bits = array();
				foreach ($lo as $lo_name => $lo_n) {
					if (is_int($lo_n) && $lo_n > 0 && isset(JobResultProcessor::INSTALLED_LEFTOVERS[$lo_name])) {
						list($lo_label, $lo_removal) = JobResultProcessor::INSTALLED_LEFTOVERS[$lo_name];
						$lo_bits[] = $lo_label . ($lo_n > 1 ? ' (' . $lo_n . ')' : '') . ': ' . $lo_removal;
					}
				}
				if ($lo_bits) {
					echo '<tr><td>Left from older versions <span class="text-muted small">things an older version put here</span></td>';
					echo '<td><span class="badge bg-secondary">' . count($lo_bits) . ' kind' . (count($lo_bits) === 1 ? '' : 's') . '</span>'
						. '<div class="small text-muted">' . implode('<br>', array_map('htmlspecialchars', $lo_bits))
						. '</div></td><td></td></tr>';
				}
			}
			// The mail apps gateway (host_report 1.20), where it is installed.
			// Idle by design while no site has mail apps on; otherwise it must
			// run and greet each site's mail programs (plane:mail_gateway).
			$mg = $hr['mail_gateway'] ?? null;
			if (is_array($mg)) {
				$mg_unit = 'joinery-mail-gateway';
				$mg_sites = $mg['sites'];
				$mg_silent = array();
				foreach ($mg_sites as $mg_site) {
					if ($mg_site['imap'] === 'no_answer' || $mg_site['submission'] === 'no_answer') {
						$mg_silent[] = $mg_site['name'] !== '' ? $mg_site['name'] : $mg_site['site'];
					}
				}
				if (!$mg_sites) {
					list($text, $cls) = array('Off: no site has mail apps on', 'secondary');
				} elseif ($mg['state'] === 'active' && $mg_silent) {
					list($text, $cls) = array('Not answering', 'danger');
				} else {
					list($text, $cls) = $svc_status($mg['state']);
				}
				$mg_note = 'version ' . $mg['version'] . ', ' . count($mg_sites) . ' site(s) on'
					. (is_int($mg['connections']) ? ', ' . $mg['connections'] . ' connection(s)' : '');
				foreach ($mg_sites as $mg_site) {
					if (is_int($mg_site['days_left']) && $mg_site['days_left'] < IncidentSourceMailGateway::WARNING_DAYS) {
						$mg_note .= '; ' . ($mg_site['name'] !== '' ? $mg_site['name'] : $mg_site['site']) . ' certificate: '
							. $mg_site['days_left'] . ' days left';
					}
				}
				if ($mg_silent) {
					$mg_note .= '; not answering for ' . implode(', ', $mg_silent);
				}
				echo '<tr><td>Mail apps gateway <span class="text-muted small">' . $hr_str($mg_unit) . '</span></td>';
				echo '<td><span class="badge bg-' . $cls . '">' . htmlspecialchars($text) . '</span>'
					. '<div class="small text-muted">' . htmlspecialchars($mg_note) . '</div></td><td class="text-end">';
				if ($mg_sites && $can_restart && array_key_exists($mg_unit, JobCommandBuilder::RESTART_UNIT_UNITS)) {
					$form_id = 'nodeActionRestartUnit_mail_gateway';
					$confirm = 'Restart the mail apps gateway on this machine now? Mail programs connected to it reconnect; nothing stored is lost.';
					echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Restart</button>';
					echo '<form id="' . $hr_str($form_id) . '" method="post" action="'
						. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
						. '<input type="hidden" name="action" value="restart_unit">'
						. '<input type="hidden" name="unit" value="' . $hr_str($mg_unit) . '">'
						. SmAdminCsrf::field() . '</form>';
				}
				if (JobCommandBuilder::has_primitive($node, 'unit_journal') && JobCommandBuilder::log_access_refusal($node) === null
						&& array_key_exists($mg_unit, JobCommandBuilder::unit_journal_readable_units_for($node))) {
					echo ' <button type="submit" form="nodeActionUnitJournal_mail_gateway"'
						. ' class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
						. ' title="Read the gateway\'s state, its exit status and the last 100 lines of its journal, redacted on the node">Why?</button>';
					echo '<form id="nodeActionUnitJournal_mail_gateway" method="post" action="'
						. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
						. '<input type="hidden" name="action" value="unit_journal">'
						. '<input type="hidden" name="unit" value="' . $hr_str($mg_unit) . '">'
						. '<input type="hidden" name="lines" value="100">'
						. SmAdminCsrf::field() . '</form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			// A Docker host's site containers, each with a Restart.
			$containers = $hr['containers'] ?? null;
			if (is_array($containers) && $containers) {
				$can_restart_c = JobCommandBuilder::has_primitive($node, 'restart_container');
				$can_hold_c = JobCommandBuilder::has_primitive($node, 'hold_container');
				$can_recreate_c = JobCommandBuilder::has_primitive($node, 'recreate_site');
				echo '<div class="text-muted small text-uppercase mt-3 mb-1">Site containers</div>';
				echo '<table class="table table-sm mb-0 align-middle"><tbody>';
				// A small posted form for one container, behind the system modal.
				$container_form = function ($form_id, $fields) use ($hr_str, $base_url) {
					$out = '<form id="' . $hr_str($form_id) . '" method="post" action="'
						. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>';
					foreach ($fields as $k => $v) {
						$out .= '<input type="hidden" name="' . $hr_str($k) . '" value="' . $hr_str($v) . '">';
					}
					return $out . SmAdminCsrf::field() . '</form>';
				};
				foreach ($containers as $c) {
					$c_held = !empty($c['held']);
					$held_words = '';
					if ($c_held) {
						// Stopped on purpose, and kept stopped: no restart by Docker
						// or container_health, and nothing on this plane watches it.
						$ctext = 'Held stopped'; $ccls = 'secondary';
						$held_words = ManagementJob::hold_words((int)$node->key, (string)$c['name']);
						$held_words = '<div class="small text-muted">'
							. htmlspecialchars($held_words !== '' ? $held_words : 'Held on the server itself; no hold from here is on record.') . '</div>';
					} elseif (!empty($c['replacing'])) {
						// Down on purpose until its new container answers (recreate_site).
						$ctext = 'Being replaced'; $ccls = 'info';
					} elseif ($c['state'] !== 'running') {
						$ctext = 'Not running'; $ccls = 'danger';
					} else {
						$ctext = 'Running'; $ccls = 'success';
					}
					echo '<tr><td>' . $hr_str($c['name']) . $site_figures($c) . '</td><td><span class="badge bg-' . $ccls . '">' . $hr_str($ctext) . '</span>' . $held_words . '</td><td class="text-end">';
					$c_sus = $c_held ? HostedSuspensions::open_for_container($node, (string)$c['name']) : null;
					if ($c_sus !== null) {
						echo '<span class="small text-muted">Suspended; Unsuspend on its own page</span>';
					} elseif ($can_hold_c && $c_held) {
						$form_id = 'nodeActionStartContainer_' . $c['name'];
						$confirm = 'Start ' . $c['name'] . ' again? It is a working site from then on: Docker restarts it, and it is watched, backed up and upgraded like any other.';
						echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Start</button>';
						echo $container_form($form_id, ['action' => 'hold_container', 'op' => 'start', 'name' => $c['name']]);
					} elseif ($can_hold_c && $c['state'] === 'running') {
						$form_id = 'nodeActionHoldContainer_' . $c['name'];
						$ask = 'Hold ' . $c['name'] . ' stopped? The site goes down and stays down, through reboots, until it is started here; '
							. 'its data and volumes are kept. Nothing watches, backs up or upgrades it meanwhile. Why is it held? (shown on its page)';
						echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075 me-1"'
							. ' data-jy-prompt="' . $hr_str($ask) . '" data-jy-prompt-form="' . $hr_str($form_id) . '" data-jy-prompt-field="reason"'
							. ' data-jy-confirm-label="Hold stopped" data-jy-confirm-style="danger">Hold stopped</button>';
						echo $container_form($form_id, ['action' => 'hold_container', 'op' => 'stop', 'name' => $c['name'], 'reason' => '']);
					}
					if ($can_recreate_c && !$c_held && empty($c['replacing']) && $c['state'] === 'running') {
						$form_id = 'nodeActionRecreateSite_' . $c['name'];
						$confirm = 'Replace the container ' . $c['name'] . ' with a new one on this host\'s current base image? '
							. 'The image is built first while the site serves; the site is then down for the swap, about ten seconds. '
							. 'Its code, data and volumes are kept. If the new container does not come up, the old image is put back.';
						echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075 me-1"'
							. ' title="Build a new container for this site from the host\'s current base image (its OS, with Ubuntu\'s fixes) and swap it in"'
							. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Replace</button>';
						echo $container_form($form_id, ['action' => 'recreate_site', 'name' => $c['name']]);
					}
					if ($can_restart_c && !$c_held) {
						$form_id = 'nodeActionRestartContainer_' . $c['name'];
						$confirm = 'Restart the container ' . $c['name'] . '? The site is down while it restarts; its data and volumes are kept.';
						echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Restart</button>';
						echo '<form id="' . $hr_str($form_id) . '" method="post" action="'
							. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
							. '<input type="hidden" name="action" value="restart_container">'
							. '<input type="hidden" name="name" value="' . $hr_str($c['name']) . '">'
							. SmAdminCsrf::field() . '</form>';
					}
					echo '</td></tr>';
				}
				echo '</tbody></table>';
				// A site's limits changed without a rebuild (multi_tenant_docker_hosts
				// WP6): memory and CPU on the running container, the disk allowance
				// on the host's disk pool.
				if (JobCommandBuilder::has_primitive($node, 'site_limits')) {
					$sl_sites = [];
					foreach ($containers as $c) { if (empty($c['held'])) { $sl_sites[$c['name']] = $c['name']; } }
					if ($sl_sites) {
						echo '<details class="mt-1"><summary class="small text-muted" style="cursor:pointer;">Change a site\'s limits</summary>';
						$fw_sl = $page->getFormWriter('site_limits_form', ['action' => $base_url . '&tab=overview']);
						$fw_sl->begin_form();
						$fw_sl->hiddeninput('action', '', ['id' => 'site_limits_action', 'value' => 'site_limits']);
						$fw_sl->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'site_limits_csrf', 'value' => SmAdminCsrf::token()]);
						$fw_sl->dropinput('name', 'Site', ['options' => $sl_sites]);
						$fw_sl->textinput('memory', 'Memory', ['placeholder' => '512m', 'maxlength' => 8,
							'helptext' => 'Restarts the site, so PostgreSQL and PHP size themselves to it.']);
						$fw_sl->textinput('cpus', 'CPU ceiling (cores)', ['placeholder' => '1.0', 'maxlength' => 8]);
						$fw_sl->textinput('disk', 'Disk allowance', ['placeholder' => '4g', 'maxlength' => 8,
							'helptext' => 'Only on a multi-tenant host; none takes it away. Leave a field empty to keep it. A memory limit or CPU ceiling is lifted by rebuilding the site (install.sh site --memory=none).']);
						$fw_sl->submitbutton('btn_site_limits', 'Change limits', ['class' => 'btn btn-sm btn-outline-secondary']);
						$fw_sl->end_form();
						echo '</details>';
					}
				}
			}
			$svc_body = ob_get_clean();
		} elseif (!empty($status_data['postgres_status']) || !empty($status_data['cron_last_run'])) {
			// No host report: what the status check says about the two it sees.
			ob_start();
			$svc_kind = 'status';
			if (!empty($status_data['postgres_status'])) {
				$pg_ok = $status_data['postgres_status'] === 'accepting connections';
				echo '<div>Database <span class="badge bg-' . ($pg_ok ? 'success' : 'danger') . '">' . ($pg_ok ? 'Running' : 'Not running') . '</span></div>';
			}
			if ($site_quiet) {
				echo '<div class="mt-1">Scheduled tasks</div>' . $tasks_held;
			} else {
				list($ran_words, $ran_ok) = $tasks_ran();
				if ($ran_words !== '') {
					echo '<div class="mt-1">Scheduled tasks <span class="badge bg-' . ($ran_ok ? 'success' : 'warning') . '">'
						. ($ran_ok ? 'Running' : 'Not running') . '</span></div>'
						. '<div class="small text-muted">' . htmlspecialchars($ran_words) . '</div>';
				}
			}
			echo '<div class="small text-muted mt-2">' . (JobCommandBuilder::has_primitive($node, 'host_report')
				? 'The rest arrives with the node\'s first host report.'
				: htmlspecialchars(AgentVocabulary::needs_newer_agent_text($node, ['host_report']))) . '</div>';
			$svc_body = ob_get_clean();
		}

		// The Services row: everything running, or what is not.
		if ($svc_body !== null) {
			$svc_tone = 'ok';
			$svc_down = array();
			$svc_bits = array();
			if ($svc_kind === 'units') {
				$svc_n = 0;
				foreach ($hr['expected_units'] as $unit => $state) {
					if (in_array($state, array('absent', 'unknown'), true)) { continue; }
					$svc_n++;
					if ($state !== 'active') { $svc_down[] = $svc_names[$unit] ?? $unit; }
				}
				if (is_array($mg) && $mg['sites']) {
					$svc_n++;
					if ($mg['state'] !== 'active' || $mg_silent) { $svc_down[] = 'Mail apps gateway'; }
				}
				$svc_bits[] = $svc_down ? '' : 'All ' . $svc_n . ' running';
				$sc_n = 0;
				$sc_held = 0;
				foreach ((is_array($containers) ? $containers : array()) as $c) {
					if (!empty($c['held'])) { $sc_held++; continue; }
					$sc_n++;
					if (empty($c['replacing']) && $c['state'] !== 'running') { $svc_down[] = (string)$c['name']; }
				}
				if ($sc_n) { $svc_bits[] = $sc_n . ' site container' . ($sc_n === 1 ? '' : 's'); }
				if ($sc_held) { $svc_bits[] = $sc_held . ' held stopped'; }
			} else {
				if (!empty($status_data['postgres_status']) && $status_data['postgres_status'] !== 'accepting connections') {
					$svc_down[] = 'Database';
				} elseif (!empty($status_data['postgres_status'])) {
					$svc_bits[] = 'Database running';
				}
				if ($svc_kind === 'container') { $svc_bits[] = 'the machine\'s services are on its host\'s page'; }
			}
			if ($svc_down) {
				$svc_tone = 'bad';
				array_unshift($svc_bits, 'Not running: ' . htmlspecialchars(implode(', ', $svc_down)));
			}
			if (!$site_quiet) {
				list($ran_words, $ran_ok) = $tasks_ran();
				if ($ran_words !== '' && !$ran_ok) {
					$svc_tone = $worse($svc_tone, 'warn');
					$svc_bits[] = 'scheduled tasks are late';
				}
			}
			$status_rows[] = array('title' => 'Services', 'tone' => $svc_tone,
				'summary' => implode(' · ', array_filter($svc_bits, 'strlen')), 'body' => $svc_body);
		}

		// Certificates: what each of the site's names serves, read on the machine
		// (the node's certificate_expiry recipe renews one under 14 days).
		$cert_rows = array();
		if ($hr && is_array($hr['served_certificates'] ?? null)) {
			foreach ($hr['served_certificates'] as $c) {
				$cert_rows[] = array($c['domain'], (int)$c['days_left'], !empty($c['self_signed']));
			}
		}
		$cert_expiry = $node->get('mgn_cert_expiry_ts');
		if (!$cert_rows && $cert_expiry) {
			$cert_rows[] = array(parse_url((string)$node->get('mgn_site_url'), PHP_URL_HOST) ?: (string)$node->get('mgn_host'),
				(int)floor((strtotime($cert_expiry . ' UTC') - time()) / 86400));
		}
		if (!$cert_rows && !empty($status_data['ssl_expiry_ts'])) {
			$cert_rows[] = array(parse_url((string)$node->get('mgn_site_url'), PHP_URL_HOST) ?: 'this site',
				(int)(($status_data['ssl_expiry_ts'] - time()) / 86400));
		}
		$ssl_state = $node->get('mgn_ssl_state');
		if ($cert_rows || $ssl_state !== null) {
			ob_start();
			$any_self_signed = false;
			foreach ($cert_rows as $row) {
				$days = $row[1];
				$cls = $days < 14 ? 'danger' : ($days <= 30 ? 'warning' : 'success');
				$label = $days < 0 ? 'expired' : $days . ' days';
				// A certificate that signs itself (the install placeholder) is no
				// browser's, however long it has left.
				if (!empty($row[2])) {
					$any_self_signed = true;
					$cls = 'warning';
					$label = 'self-signed';
				}
				echo '<div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1"><span class="small">' . htmlspecialchars($row[0]) . '</span>'
					. '<span class="badge bg-' . $cls . '" style="white-space:nowrap">' . htmlspecialchars($label) . '</span></div>';
			}
			if ($any_self_signed) {
				echo '<div class="small text-muted mt-2">Self-signed: the placeholder this site answers with until a real certificate lands. A visitor who reaches this machine directly gets a browser warning; one who comes through a proxy that serves its own certificate (Cloudflare, or the host in front of a container site) does not.</div>';
			}
			$ssl_words = array('pending' => array('Waiting for DNS and certbot', 'warning'), 'failed' => array('Failed: see SSL Setup below', 'danger'),
				'active' => array('Active', 'success'));
			$sw = $ssl_words[(string)$ssl_state] ?? array('None configured', 'secondary');
			if (!$cert_rows) {
				echo '<span class="badge bg-' . $sw[1] . '">' . htmlspecialchars($sw[0]) . '</span>';
			}
			echo '<div class="small text-muted mt-2">Each renews by itself 14 days before it runs out. Green over 30 days, amber 14 to 30, red under 14.</div>';
			$cert_body = ob_get_clean();
			// One line: how many, and the nearest expiry.
			$cert_tone = 'ok';
			if ($cert_rows) {
				// A self-signed placeholder's long life says nothing about renewal.
				$cert_real = array_values(array_filter($cert_rows, function ($r) { return empty($r[2]); }));
				$cert_n = count($cert_rows);
				$cert_summary = $cert_n === 1 ? '1 certificate' : $cert_n . ' certificates';
				$cert_tone = $any_self_signed ? 'warn' : 'ok';
				if ($cert_real) {
					$cert_min = min(array_map(function ($r) { return $r[1]; }, $cert_real));
					$cert_tone = $cert_min < 14 ? 'bad' : ($cert_min <= 30 ? $worse($cert_tone, 'warn') : $cert_tone);
					$cert_summary .= $cert_min < 0 ? ', one has expired'
						: ', ' . (count($cert_real) === 1 ? 'valid' : 'the soonest') . ' for ' . $cert_min . ' more days';
				}
				if ($any_self_signed) {
					$cert_summary .= ' · self-signed placeholder in use';
				}
			} else {
				$cert_summary = htmlspecialchars($sw[0]);
				$cert_tone = array('warning' => 'warn', 'danger' => 'bad', 'success' => 'ok')[$sw[1]] ?? 'info';
			}
			$status_rows[] = array('title' => 'Certificates', 'tone' => $cert_tone, 'summary' => $cert_summary, 'body' => $cert_body);
		}

		// The machine: what wants a person's eye, and when it last updated itself.
		// A container site's agent cannot see its host; the host's node says it.
		if ($hr && ($units_known || trim((string)$node->get('mgn_container_name')) === '')) {
			ob_start();
			// What the Machine row's one line says, worst first.
			$mc_tone = 'ok';
			$mc_bits = array();
			if ($hr['reboot_required'] === true) {
				// A report from before host_report 1.8 says no time, and reads as overdue.
				$reboot_since = $hr['reboot_required_since'] ?? 'unknown';
				$reboot_overdue = !is_int($reboot_since) || $reboot_since < time() - 86400;
				$mc_tone = $worse($mc_tone, $reboot_overdue ? 'warn' : 'info');
				$mc_bits[] = 'reboot pending to finish updates';
				echo '<div><span class="badge bg-' . ($reboot_overdue ? 'warning' : 'secondary') . '">Reboot required</span>'
					. (is_int($reboot_since) ? ' <span class="small text-muted">asked for ' . $hr_str($hr_when($reboot_since)) . '</span>' : '')
					. '</div>';
				// What the Reboot When Quiet task is doing about it.
				if (trim((string)$node->get('mgn_container_name')) === '') {
					echo '<div class="small text-muted">' . htmlspecialchars(ucfirst(RebootWhenQuietRunner::waiting_words($node))) . '.</div>';
				}
			} elseif ($hr['reboot_required'] === false) {
				echo '<div><span class="badge bg-success">No reboot pending</span></div>';
			}
			// The last reboot this plane asked for (reboot_machine): asked,
			// refused, waiting to come back, or back (a host report with a
			// new boot id).
			$last_reboot = JobResultProcessor::last_reboot($node);
			if ($last_reboot) {
				$lr_job = $last_reboot['job'];
				$lr_link = '<a href="/admin/server_manager/job_detail?job_id=' . (int)$lr_job->key . '">';
				$lr_asked = $lr_job->get_local('mjb_create_time', 'M j, g:i A');
				$lr_result = json_decode((string)$lr_job->get('mjb_result'), true);
				$lr_params = json_decode((string)$lr_job->get('mjb_parameters'), true);
				$lr_auto = is_array($lr_params) && ($lr_params['automatic'] ?? '') === 'reboot_when_quiet' ? ' automatically' : '';
				if (!empty($last_reboot['came_back_at'])) {
					echo '<div class="small mt-2">' . $lr_link . 'Rebooted</a>' . $lr_auto . ': asked ' . $hr_str($lr_asked) . ', back by '
						. $hr_str(LibraryFunctions::convert_time((string)$last_reboot['came_back_at'], 'UTC', $session->get_timezone(), 'g:i A')) . '</div>';
				} elseif ($last_reboot['scheduled']) {
					$lr_age = time() - (int)strtotime($last_reboot['asked_at'] . ' UTC');
					echo '<div class="small mt-2 ' . ($lr_age > 1800 ? 'text-danger' : 'text-muted') . '">' . $lr_link . 'Reboot</a> asked ' . $hr_str($lr_asked)
						. ($lr_age > 1800 ? ': not seen back since (no host report with a new boot id)' : ': waiting for the machine to come back') . '</div>';
				} elseif (in_array($last_reboot['status'], ['failed', 'refused', 'lost', 'cancelled'], true)) {
					$lr_why = is_array($lr_result) && !empty($lr_result['reason']) ? (string)$lr_result['reason'] : trim((string)$lr_job->get('mjb_error_message'));
					echo '<div class="small mt-2 text-muted">' . $lr_link . 'Reboot</a> asked ' . $hr_str($lr_asked) . ' was not done'
						. ($lr_why !== '' ? ': ' . htmlspecialchars($lr_why) : '') . '</div>';
				} elseif ((string)$lr_job->get('mjb_status') !== 'completed') {
					echo '<div class="small mt-2 text-muted">' . $lr_link . 'Reboot</a> asked ' . $hr_str($lr_asked) . ': waiting for the node to take it</div>';
				}
			}
			// A reboot, here; the questions about the machine (what it listens
			// on, its network, its workers) are on the Diagnostics tab.
			$mb_buttons = [];
			if (JobCommandBuilder::has_primitive($node, 'reboot_machine') && trim((string)$node->get('mgn_container_name')) === '') {
				$reboot_why = JobCommandBuilder::reboot_refusal($node);
				if ($reboot_why === null) {
					$enc = $hr['data_root_encryption'] ?? null;
					$reboot_ask = 'Reboot ' . (string)$node->get('mgn_name') . '? Its sites go down while it restarts, usually for a minute or two, and come back by themselves.'
						. (is_array($enc) ? ' Its encrypted data root opens through its escrow holder.' : '')
						. ' The reboot starts twenty seconds after the node takes the job.';
					$mb_buttons[] = '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . htmlspecialchars($reboot_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionRebootMachine">Reboot</button>';
				} else {
					$mb_buttons[] = '<span class="small text-muted">Not rebooted from here: ' . htmlspecialchars($reboot_why) . '</span>';
				}
			}
			if ($mb_buttons) {
				echo '<div class="mt-2 d-flex flex-wrap gap-1 align-items-center">' . implode(' ', $mb_buttons) . '</div>';
			}
			// When the Reboot When Quiet task may reboot it: the setting, and a
			// button for each other choice.
			if (trim((string)$node->get('mgn_container_name')) === '') {
				$ar_mode = RebootWhenQuietRunner::mode($node);
				$ar_words = array('quiet' => 'when nobody is busy on it', 'window' => 'only in the nightly window (04:00-05:00 UTC)', 'never' => 'never');
				$ar_labels = array('quiet' => 'When quiet', 'window' => 'Nightly window only', 'never' => 'Never');
				echo '<div class="mt-2 small d-flex flex-wrap gap-1 align-items-center">Reboots by itself ' . htmlspecialchars($ar_words[$ar_mode]) . '.';
				foreach ($ar_labels as $ar_m => $ar_label) {
					if ($ar_m === $ar_mode) { continue; }
					echo '<form method="post" action="' . $base_url . '" class="m-0 d-inline">' . SmAdminCsrf::field()
						. '<input type="hidden" name="action" value="auto_reboot"><input type="hidden" name="mode" value="' . $ar_m . '">'
						. '<button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075">' . $ar_label . '</button></form>';
				}
				echo '</div>';
			}
			if ($hr['failed_units'] === 'unknown') {
				echo '<div class="mt-2 text-muted small">Failed units: unknown</div>';
			} elseif (count($hr['failed_units']) === 0) {
				echo '<div class="mt-2"><span class="badge bg-success">No failed units</span></div>';
			} else {
				// A failed unit the plane can name and could not ask about was
				// the whole reason unit_journal exists. The buttons are offered
				// for a unit on the compiled list; anything else is named
				// without one, because the node would refuse it.
				$can_ask = JobCommandBuilder::has_primitive($node, 'unit_journal')
					&& JobCommandBuilder::log_access_refusal($node) === null;
				// Clear needs no log access: it reads nothing.
				$can_clear = JobCommandBuilder::has_primitive($node, 'reset_failed_unit');
				$mc_tone = 'bad';
				$mc_bits[] = count($hr['failed_units']) . ' failed unit' . (count($hr['failed_units']) === 1 ? '' : 's');
				echo '<div class="mt-2 small text-uppercase text-danger">Failed units</div><ul class="list-unstyled mb-0 text-danger">';
				foreach ($hr['failed_units'] as $unit) {
					echo '<li>' . $hr_str($unit);
					$bare = preg_replace('/\.service$/', '', (string)$unit);
					if ($can_ask && array_key_exists($bare, JobCommandBuilder::unit_journal_readable_units_for($node))) {
						echo ' <button type="submit" form="nodeActionUnitJournal_' . $hr_str($bare)
							. '" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' title="Read this unit\'s state, its exit status and the last 100 lines of its journal, redacted on the node">Why?</button>';
						echo '<form id="nodeActionUnitJournal_' . $hr_str($bare) . '" method="post" action="'
							. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
							. '<input type="hidden" name="action" value="unit_journal">'
							. '<input type="hidden" name="unit" value="' . $hr_str($bare) . '">'
							. '<input type="hidden" name="lines" value="100">'
							. SmAdminCsrf::field() . '</form>';
					}
					if ($can_clear && array_key_exists($bare, JobCommandBuilder::clearable_units_for($node))) {
						$form_id = 'nodeActionResetUnit_' . $bare;
						$confirm = 'Clear the failed record for ' . $bare . '? This clears the record only: it does not start, '
							. 'stop or fix the unit. If the unit is still broken it fails again the next time it runs, '
							. 'and this page names it again.';
						if (array_key_exists($bare, JobCommandBuilder::CLEAR_ONLY_UNITS)) {
							// The one kind of unit cleared without a Why? first: its journal is not read.
							$confirm = 'Clear the failed record for ' . $bare . '? This is a stage of cloud-init, the server\'s first setup. '
								. 'A record like this is expected after a power cycle or an address change on a server that was already set up. '
								. 'Clearing it clears the record only: it does not run setup again, and it cannot tell a first setup that really failed '
								. 'from that case, because this unit\'s journal is not read. If the server was never finished, clearing hides that.';
						}
						echo ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' title="Clear systemd\'s record that this unit failed"'
							. ' data-jy-confirm="' . $hr_str($confirm) . '" data-jy-submit="' . $hr_str($form_id) . '">Clear</button>';
						echo '<form id="' . $hr_str($form_id) . '" method="post" action="'
							. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
							. '<input type="hidden" name="action" value="reset_failed_unit">'
							. '<input type="hidden" name="unit" value="' . $hr_str($bare) . '">'
							. SmAdminCsrf::field() . '</form>';
					}
					echo '</li>';
				}
				echo '</ul>';
				if (count($hr['failed_units']) >= JobResultProcessor::HOST_REPORT_MAX_LIST) {
					echo '<small class="text-muted">first ' . (int)JobResultProcessor::HOST_REPORT_MAX_LIST . ' only</small>';
				}
			}
			// The kernel events that explain a write that failed, and the kernel's own
			// warnings (a shared host's raise plane:kernel_warning): counts only.
			// Each is weighed by what it means: running out of memory or disk, an
			// I/O error or a full connection table lost something; a kernel
			// warning wants a look; a SYN queue overflow lost nothing, since every
			// machine pins tcp_syncookies on and the kernel answers the burst with
			// cookies ("Possible SYN flooding ... Sending cookies").
			if (is_array($hr['kernel_events_24h'])) {
				$kernel_words = array(
					'oom' => array('ran out of memory', 'bad'), 'enospc' => array('disk full', 'bad'), 'io_error' => array('I/O errors', 'bad'),
					'conntrack_full' => array('connections dropped (connection table full)', 'warn'),
					'kernel_warning' => array('kernel warnings', 'warn'),
					'syn_flood' => array('bursts of new connections answered with SYN cookies (nothing dropped)', 'info'),
				);
				$k_shown = false;
				foreach ($kernel_words as $k => $kw) {
					$k_n = $hr['kernel_events_24h'][$k] ?? null;
					if (!is_int($k_n) || $k_n <= 0) { continue; }
					$k_shown = true;
					$k_cls = array('bad' => 'text-danger', 'warn' => 'text-warning', 'info' => 'text-muted')[$kw[1]];
					// When the kind first and last appeared (host_report 1.59), in UTC as the node's own log reads.
					$k_t = $hr['kernel_event_times_24h'][$k] ?? null;
					$k_when = '';
					if (is_array($k_t) && is_int($k_t['first'] ?? null) && is_int($k_t['last'] ?? null)) {
						$k_when = $k_t['first'] === $k_t['last']
							? ', at ' . gmdate('M j H:i', $k_t['last']) . ' UTC'
							: ', first ' . gmdate('M j H:i', $k_t['first']) . ', last ' . gmdate('M j H:i', $k_t['last']) . ' UTC';
					}
					echo '<div class="mt-2 small ' . $k_cls . '">Kernel, last 24h: ' . $k_n . ' ' . $hr_str($kw[0]) . $hr_str($k_when) . '</div>';
					if ($kw[1] !== 'info') {
						$mc_tone = $worse($mc_tone, $kw[1]);
						$mc_bits[] = 'kernel: ' . $k_n . ' ' . $kw[0];
					}
				}
				if (!$k_shown) {
					echo '<div class="mt-2 text-muted small">Kernel, last 24h: nothing to report</div>';
				}
			}
			// The connection table now (host_report 1.47; plane:connection_table raises 80%).
			$ct = $hr['conntrack'] ?? null;
			if (is_array($ct)) {
				$ct_warn = $ct['percent'] >= IncidentSourceConnectionTable::WARN_PERCENT;
				echo '<div class="mt-1 small ' . ($ct_warn ? 'text-warning' : 'text-muted') . '">Connection table: '
					. number_format($ct['count']) . ' of ' . number_format($ct['max']) . ' in use (' . (int)$ct['percent'] . '%)'
					. ($ct_warn ? '. A full table drops every new connection.' : '') . '</div>';
				if ($ct_warn) {
					$mc_tone = $worse($mc_tone, 'warn');
					$mc_bits[] = 'connection table ' . (int)$ct['percent'] . '% full';
				}
			}
			// When the machine booted and how the run before it ended (host_report 1.60).
			$lb = $hr['last_boot'] ?? null;
			if (is_array($lb) && is_int($lb['booted_at'])) {
				$lb_bad = $lb['previous_end'] === 'none';
				echo '<div class="mt-1 small ' . ($lb_bad ? 'text-warning' : 'text-muted') . '">Booted '
					. $hr_str(gmdate('M j H:i', $lb['booted_at'])) . ' UTC. How the run before it ended: '
					. $hr_str(JobResultProcessor::BOOT_END_WORDS[$lb['previous_end']]) . '.</div>';
			}
			// The kernel and network settings every machine pins, as the running kernel
			// holds them (a setting that does not raises plane:kernel_settings).
			$hd = $hr['hardening'] ?? null;
			if (is_array($hd)) {
				if ($hd['state'] === 'ok') {
					// A setting this kernel lacks, or the report could not read, is said, not held (reviewer2 R4).
					$hd_unread = is_int($hd['unread']) && $hd['unread'] > 0 ? ', ' . (int)$hd['unread'] . ' unread' : '';
					echo '<div class="mt-1 text-muted small">Kernel settings: all held'
						. (is_int($hd['pinned']) ? ' (' . (int)$hd['pinned'] . ' pinned' . $hd_unread . ')' : '') . '</div>';
				} else {
					$loose = array();
					foreach ($hd['drift'] as $d) { $loose[] = $d['key'] . ' is ' . $d['live'] . ', not ' . $d['want']; }
					$mc_tone = 'bad';
					$mc_bits[] = 'kernel settings not held';
					echo '<div class="mt-1 text-danger small">Kernel settings not held: '
						. $hr_str($loose ? implode('; ', $loose) : 'the report did not name them') . '</div>';
				}
			}
			// The PHP service's fence (host_report 1.67): on, or the machine's own reason why not.
			// Said, not alarmed: a machine with no fence serves as it always did.
			$ps = $hr['php_sandbox'] ?? null;
			if (is_array($ps)) {
				echo '<div class="mt-1 text-muted small">PHP fence: ' . ($ps['state'] === 'fenced' ? 'on'
					: 'off' . (($ps['reason'] ?? '') !== '' ? ' (' . $hr_str($ps['reason']) . ')' : '')) . '</div>';
				if (($ps['binding'] ?? 'unknown') !== 'unknown') {
					echo '<div class="mt-1 text-muted small">PHP binds system libraries: ' . ($ps['binding'] === 'startup' ? 'at start-up only'
						: 'from any page' . (($ps['binding_reason'] ?? '') !== '' ? ' (' . $hr_str($ps['binding_reason']) . ')' : '')) . '</div>';
				}
				$pgs = $hr['postgresql_sandbox'] ?? null;
				if (is_array($pgs)) {
					echo '<div class="mt-1 text-muted small">PostgreSQL fence: ' . ($pgs['state'] === 'fenced' ? 'on'
						: 'off' . (($pgs['reason'] ?? '') !== '' ? ' (' . $hr_str($pgs['reason']) . ')' : '')) . '</div>';
				}
				// The fence's details, and its switch (agent 1.155.0). The
				// switch is offered by what the machine last reported: off
				// where it is fenced, on where the off switch or a failed
				// proof is what holds it off.
				$ps_buttons = '';
				$ps_form = function ($id, $action, $op) use ($hr_str, $base_url) {
					return '<form id="' . $hr_str($id) . '" method="post" action="' . htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
						. '<input type="hidden" name="action" value="' . $hr_str($action) . '">'
						. ($op !== '' ? '<input type="hidden" name="op" value="' . $hr_str($op) . '">' : '')
						. SmAdminCsrf::field() . '</form>';
				};
				if (JobCommandBuilder::has_primitive($node, 'php_sandbox_status')) {
					$ps_buttons .= '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075" data-jy-submit="nodeActionPhpSandboxStatus">Fence details</button>'
						. $ps_form('nodeActionPhpSandboxStatus', 'php_sandbox_status', '');
				}
				if (JobCommandBuilder::has_primitive($node, 'php_sandbox')) {
					$ps_reason = (string)($ps['reason'] ?? '');
					if ($ps['state'] === 'fenced') {
						$ps_buttons .= ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . $hr_str('Take the PHP fence off this machine? PHP restarts once, and code that gets to run inside PHP can again write the code tree and see the whole machine as the web user. It stays off until turned on here or on the machine.')
							. '" data-jy-submit="nodeActionPhpSandboxOff">Take the fence off</button>' . $ps_form('nodeActionPhpSandboxOff', 'php_sandbox', 'off');
					} elseif (strpos($ps_reason, 'php-sandbox.off is there') !== false || strpos($ps_reason, 'failed its proof') !== false) {
						$ps_buttons .= ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . $hr_str('Try the PHP fence again on this machine? PHP restarts once and every site is asked to prove it can still write its folders; if one cannot, the fence is taken back.')
							. '" data-jy-submit="nodeActionPhpSandboxOn">Try the fence again</button>' . $ps_form('nodeActionPhpSandboxOn', 'php_sandbox', 'on');
					}
				}
				if ($ps_buttons !== '') {
					echo '<div class="mt-1">' . $ps_buttons . '</div>';
				}
			}
			// The modules the kernel never loads (host_report 1.66): which of the list are loaded
			// anyway, which the machine's file does not refuse, and one left off for a driver.
			$nl = $hr['never_load'] ?? null;
			if (is_array($nl)) {
				$nl_held = array();
				foreach ($nl['held'] as $h) {
					$nl_held[] = $h['name'] . ' is left loadable for ' . ($h['holders'] ? implode(', ', $h['holders']) : 'a loaded module')
						. (is_int($h['more']) && $h['more'] > 0 ? ' and ' . (int)$h['more'] . ' more' : '');
				}
				$nl_more = function ($list, $count) {
					return implode(', ', $list) . (is_int($count) && $count > count($list) ? ' and ' . ($count - count($list)) . ' more' : '');
				};
				if ($nl['state'] === 'ok') {
					echo '<div class="mt-1 text-muted small">Modules the kernel never loads: all refused'
						. (is_int($nl['listed']) ? ' (' . (int)$nl['listed'] . ' listed)' : '')
						. ($nl_held ? '. ' . $hr_str(implode('; ', $nl_held)) : '') . '</div>';
				} else {
					$nl_bits = array();
					if ($nl['missing'] || (is_int($nl['missing_count']) && $nl['missing_count'] > 0)) {
						$nl_bits[] = 'not refused by this machine\'s file: ' . ($nl['missing'] ? $nl_more($nl['missing'], $nl['missing_count']) : (int)$nl['missing_count']);
					}
					if ($nl['loaded'] || (is_int($nl['loaded_count']) && $nl['loaded_count'] > 0)) {
						$nl_bits[] = 'loaded until the next boot: ' . ($nl['loaded'] ? $nl_more($nl['loaded'], $nl['loaded_count']) : (int)$nl['loaded_count']);
					}
					if (is_int($nl['extra']) && $nl['extra'] > 0) {
						$nl_bits[] = (int)$nl['extra'] . ' refused that this release does not list';
					}
					if ($nl_held) { $nl_bits[] = implode('; ', $nl_held); }
					echo '<div class="mt-1 text-warning small">Modules the kernel never loads: '
						. $hr_str($nl_bits ? implode('. ', $nl_bits) : 'the report did not say what differs') . '</div>';
				}
			}
			// The nightly replacement of the host's site containers (host_report 1.31): when it last
			// checked Ubuntu for fixes to their OS, what its last run did, and a hold (plane:site_refresh).
			$sr = $hr['site_refresh'] ?? null;
			$sr_sites = is_array($hr['containers'] ?? null) && $hr['containers'];
			// The run, asked for now (agent 1.88.0): on the day a fix for a hole
			// being attacked ships, the sites need not wait for the night.
			$sr_button = '';
			$sr_need = '';
			if ($sr_sites && is_array($sr) && $sr['scheduled'] && !$sr['running']) {
				if (JobCommandBuilder::has_primitive($node, 'refresh_site_containers')) {
					$sr_ask = 'Replace ' . (string)$node->get('mgn_name') . '\'s site containers now where Ubuntu has shipped a fix?'
						. ' The host checks its base, builds it fresh when a fix is pending, then replaces each site not on it,'
						. ' one at a time; each is down for about ten to twenty seconds. A site that does not come up is put back on its previous image.';
					$sr_button = ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
						. ' title="Run the nightly replacement of this host\'s site containers now"'
						. ' data-jy-confirm="' . htmlspecialchars($sr_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionRefreshSiteContainers">Refresh now</button>';
				} else {
					$sr_need = AgentVocabulary::needs_newer_agent_html($node, ['refresh_site_containers']);
				}
			}
			if ($sr === 'none' && $sr_sites) {
				$mc_tone = 'bad';
				$mc_bits[] = 'site containers\' OS never checked';
				echo '<div class="mt-1 text-danger small">Site containers\' OS: never checked on this host. Its nightly timer was never installed, so nothing replaces its site containers when Ubuntu ships a fix.</div>';
			}
			if (is_array($sr)) {
				$sr_bits = array();
				if ($sr['checked_at'] !== '') {
					$sr_bits[] = $sr['check'] === 'failed'
						? 'the check on ' . $sr['checked_at'] . ' failed (' . $sr['check_error'] . ')'
						: 'checked ' . $sr['checked_at'] . ': ' . (is_int($sr['pending_security']) ? $sr['pending_security'] : '?') . ' security fixes pending'
							. ($sr['security_packages'] ? ' (' . implode(', ', array_slice($sr['security_packages'], 0, 6)) . (count($sr['security_packages']) > 6 ? ', ...' : '') . ')' : '');
				} else {
					$sr_bits[] = 'not checked yet';
				}
				if ($sr['base_built_at'] !== '') { $sr_bits[] = 'base built ' . $sr['base_built_at']; }
				if ($sr['ran_at'] !== '') {
					$sr_run = array('nothing_due' => 'nothing to replace', 'replaced' => 'replaced', 'held' => 'held', 'incomplete' => 'some sites passed over or held',
						'base_failed' => 'the base did not build')[$sr['run']] ?? $sr['run'];
					$sr_done = array();
					foreach ($sr['replaced'] as $x) { $sr_done[] = $x['site'] . ($x['down_seconds'] !== null ? ' (' . $x['down_seconds'] . ' s down)' : ''); }
					foreach ($sr['passed_over'] as $x) { $sr_done[] = $x['site'] . ' passed over, ' . str_replace('_', ' ', $x['why']); }
					$sr_bits[] = 'last run ' . $sr['ran_at'] . ': ' . $sr_run . ($sr_done ? ' - ' . implode(', ', $sr_done) : '');
				}
				if (is_int($sr['sites_due']) && $sr['sites_due'] > 0) { $sr_bits[] = $sr['sites_due'] . ' of ' . (is_int($sr['sites']) ? $sr['sites'] : '?') . ' sites due'; }
				if (!$sr['scheduled']) { $sr_bits[] = 'the nightly timer is off'; }
				if ($sr['running']) { $sr_bits[] = 'a run is under way now'; }
				echo '<div class="mt-1 text-muted small">Site containers\' OS: ' . $hr_str(implode('; ', $sr_bits)) . $sr_button . '</div>' . $sr_need;
				if ($sr['holds'] || $sr['run'] === 'held') {
					$mc_tone = 'bad';
					$mc_bits[] = 'site container replacement held';
				}
				foreach ($sr['holds'] as $h) {
					echo '<div class="mt-1 text-danger small">Held: ' . $hr_str($h['site'] . ($h['outcome'] === 'down' ? ' was left down' : '\'s replacement was rolled back')
						. ($h['at'] !== '' ? ' at ' . $h['at'] : '') . ($h['reason'] !== '' ? ': ' . $h['reason'] : '')
						. '. It is not replaced again on this base until a Replace of it succeeds or the hold is cleared on the host.') . '</div>';
				}
				if ($sr['run'] === 'held') {
					echo '<div class="mt-1 text-danger small">The host has stopped replacing site containers on this base (two sites rolled back, or one left down).</div>';
				}
			}
			// What the machine's sites may open toward the outside, and how fast they send (host_report
			// 1.11). A container site's own report says none: its host's says.
			$ol = $hr['outbound_limits'] ?? null;
			if (is_array($ol) && $ol['state'] !== 'none') {
				$ol_words = [
					'on'      => ['Outbound limits on', 'success', 'A rate on new connections, a cap on those open at once, no UDP, and a speed ceiling, for each site'],
					'off'     => ['Outbound limits off', 'secondary', 'Turned off on this machine (joinery-limits on turns them on)'],
					'refused' => ['Outbound limits not in force', 'danger', ''],
					'absent'  => ['No outbound limits', 'secondary', 'This machine was installed before them'],
					'unknown' => ['Outbound limits unknown', 'secondary', ''],
				];
				$ol_reasons = [
					'resolver_not_loopback' => 'The machine\'s resolver is not a loopback address, so dropping UDP would break its sites\' name lookups. Point /etc/resolv.conf at the local resolver.',
					'nft_missing'           => 'nftables is not installed.',
					'nft_refused'           => 'nftables refused the rules: see journalctl -u joinery-limits.',
				];
				$w = $ol_words[$ol['state']];
				$ol_line = ($ol['state'] === 'refused') ? ($ol_reasons[$ol['reason']] ?? 'Reason: ' . $ol['reason']) : $w[2];
				if ($ol['state'] === 'refused') {
					$mc_tone = 'bad';
					$mc_bits[] = 'outbound limits not in force';
				}
				echo '<div class="mt-2"><span class="badge bg-' . $w[1] . '">' . $hr_str($w[0]) . '</span></div>';
				if ($ol_line !== '') {
					echo '<div class="small text-muted">' . $hr_str($ol_line) . '</div>';
				}
				if ($ol['state'] === 'on' && ($ol['reason'] ?? null) === 'ceiling_failed') {
					echo '<div class="small text-warning">The speed ceiling is not in force for every site: tc refused part of it. '
						. 'The connection limits are in force; see journalctl -u joinery-limits on the machine.</div>';
				} elseif ($ol['state'] === 'on' && is_string($ol['reason'] ?? null)) {
					echo '<div class="small text-warning">The last change to them was refused ('
						. $hr_str($ol_reasons[$ol['reason']] ?? $ol['reason'])
						. '). The limits before it are in force; see journalctl -u joinery-limits on the machine.</div>';
				}
				$web_dropped = $ol['dropped_since_last'] ?? null;
				if (is_int($web_dropped) && $web_dropped > 0) {
					echo '<div class="mt-1"><span class="badge bg-warning" title="Packets the web server\'s user sent past the outbound limits, dropped. Real use never meets them.">'
						. $web_dropped . ' outbound packets dropped since the last report</span></div>';
				}
				// The figures in force (host_report 1.12): the machine's, then each
				// site whose own differ (its run spec, or its own lower ceiling).
				$ol_fig_words = function ($f) {
					$c = is_int($f['ceiling_mbit'] ?? null) ? $f['ceiling_mbit'] . ' Mbit/s at most' : 'no speed ceiling';
					return $c . '; ' . ($f['conn_rate'] ?? '?') . ' new connections a second, bursts to ' . ($f['conn_burst'] ?? '?')
						. '; ' . ($f['open_conns'] ?? '?') . ' open at once';
				};
				// Off, the same figures are what turning them on brings back (host_report 1.14).
				if (in_array($ol['state'], ['on', 'off'], true) && is_array($ol['figures'] ?? null)) {
					$ol_machine = $ol['figures'];
					$ol_lead = ($ol['state'] === 'off') ? 'When turned on, each site: ' : 'Each site: ';
					echo '<div class="small text-muted">' . $ol_lead . $hr_str($ol_fig_words($ol_machine))
						. (($ol_machine['set_by'] ?? '') === 'plane' ? ' (set from this management node)' : ' (set on the machine)') . '.</div>';
					foreach ((array)($ol['sites'] ?? []) as $ol_site => $ol_f) {
						$ol_same = ($ol_f['ceiling_mbit'] === $ol_machine['ceiling_mbit'] && $ol_f['conn_rate'] === $ol_machine['conn_rate']
							&& $ol_f['conn_burst'] === $ol_machine['conn_burst'] && $ol_f['open_conns'] === $ol_machine['open_conns']);
						if (!$ol_same) {
							$ol_site_by = (($ol_f['set_by'] ?? '') === 'plane' && ($ol_machine['set_by'] ?? '') !== 'plane')
								? ' (set from this management node)' : '';
							echo '<div class="small text-muted">' . $hr_str($ol_site) . ': ' . $hr_str($ol_fig_words($ol_f)) . $ol_site_by . '.</div>';
						}
					}
					$ol_web = $ol['web_ceiling_mbit'] ?? 'none';
					if ($ol['state'] === 'on' && is_int($ol_web) && $ol_web !== $ol_machine['ceiling_mbit']) {
						echo '<div class="small text-muted">The web server\'s user: ' . $ol_web . ' Mbit/s at most (a site asked for less).</div>';
					}
				}
				// On or off, and the figures, from here (node_outbound_and_transfer
				// WP5). The machine's own state is the switch: nothing on this
				// plane records it.
				if (in_array($ol['state'], ['on', 'off', 'refused'], true)) {
					if (JobCommandBuilder::has_primitive($node, 'outbound_limits')) {
						$ol_on = ($ol['state'] !== 'off');
						$ol_form_id = 'nodeActionOutboundLimits';
						$ol_confirm = $ol_on
							? 'Turn the outbound limits off on this machine? Its sites can then open connections freely, send UDP, and send as fast as the link allows: a hacked site can run up the provider\'s bill and draw abuse reports. They stay off until turned on here or on the machine.'
							: 'Turn the outbound limits on for this machine? Each site gets the speed ceiling and the connection limits at the figures shown.';
						echo '<div class="mt-1"><button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . $hr_str($ol_confirm) . '" data-jy-submit="' . $hr_str($ol_form_id) . '">' . ($ol_on ? 'Turn limits off' : 'Turn limits on') . '</button></div>';
						echo '<form id="' . $hr_str($ol_form_id) . '" method="post" action="'
							. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
							. '<input type="hidden" name="action" value="outbound_limits">'
							. '<input type="hidden" name="op" value="' . ($ol_on ? 'off' : 'on') . '">'
							. SmAdminCsrf::field() . '</form>';
						echo '<details class="mt-1"><summary class="small text-muted" style="cursor:pointer;">Set the figures</summary>';
						$ol_sites = ['' => 'Every site on this machine (the machine\'s figures)'];
						foreach (array_keys((array)($ol['sites'] ?? [])) as $ol_site) { $ol_sites[$ol_site] = $ol_site . ' only'; }
						$fw_ol = $page->getFormWriter('outbound_limits_form', ['action' => $base_url . '&tab=overview']);
						$fw_ol->begin_form();
						$fw_ol->hiddeninput('action', '', ['id' => 'outbound_limits_action', 'value' => 'outbound_limits']);
						$fw_ol->hiddeninput('op', '', ['id' => 'outbound_limits_op', 'value' => 'set']);
						$fw_ol->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'outbound_limits_csrf', 'value' => SmAdminCsrf::token()]);
						if (count($ol_sites) > 1) {
							$fw_ol->dropinput('site', 'For', ['options' => $ol_sites]);
						}
						$fw_ol->textinput('ceiling', 'Speed ceiling (Mbit/s)', ['placeholder' => '200', 'maxlength' => 7,
							'helptext' => 'A whole number, off for none, or default for the one below it (a site\'s: the machine\'s; the machine\'s: 200). A site\'s own setting can still lower it.']);
						$fw_ol->textinput('conn_rate', 'New connections a second', ['placeholder' => '20', 'maxlength' => 7]);
						$fw_ol->textinput('conn_burst', 'Burst above that', ['placeholder' => '100', 'maxlength' => 7]);
						$fw_ol->textinput('open_conns', 'Open at once', ['placeholder' => '256', 'maxlength' => 7,
							'helptext' => 'Leave a figure empty to keep it. Real use never meets these; they bound a hacked site.']);
						$fw_ol->submitbutton('btn_outbound_limits', 'Set figures', ['class' => 'btn btn-sm btn-outline-secondary']);
						$fw_ol->end_form();
						echo '</details>';
					} else {
						echo AgentVocabulary::needs_newer_agent_html($node, ['outbound_limits']);
					}
				}
			}
			// The nightly run, asked for now (agent 1.87.0): a fix for a hole
			// being attacked today need not wait for tomorrow morning.
			$su_button = '';
			if (JobCommandBuilder::has_primitive($node, 'install_security_updates')) {
				$su_ask = 'Install the security updates ' . (string)$node->get('mgn_name') . ' would install at its next nightly run, now?'
					. ' A service whose package is updated restarts, which takes a few seconds. The machine is not rebooted;'
					. ' if an update asks for a reboot, this page says so.';
				$su_button = ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
					. ' title="Run the machine\'s automatic security updates now instead of waiting for the nightly run"'
					. ' data-jy-confirm="' . htmlspecialchars($su_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionInstallSecurityUpdates">Install security updates now</button>';
			}
			echo '<div class="small text-muted mt-1">Security updates last ran ' . $hr_str($hr_when($hr['unattended_upgrades_last_run'])) . $su_button . '</div>';
			// The security fixes it waits for, from its hourly check, and what still runs code an update
			// replaced (host_report 1.37; fleet_security_patching WP1).
			$sp = $hr['security_pending'] ?? null;
			if ($sp === 'none') {
				echo '<div class="small text-muted">Security fixes waiting: not checked yet (the hourly check is installed by this release\'s host housekeeping)</div>';
			} elseif (is_array($sp)) {
				$sp_when = ($sp['checked_at'] !== '') ? $hr_when(strtotime($sp['checked_at'])) : 'not yet';
				if ($sp['check'] === 'failed') {
					echo '<div class="small text-warning">Security fixes waiting: the check ' . $hr_str($sp_when) . ' failed (' . $hr_str($sp['check_error']) . ')</div>';
				} elseif ($sp['check'] === 'ok') {
					$sp_critical = array();
					foreach ($sp['packages'] as $p) {
						if ($p['critical']) { $sp_critical[] = $p['package'] . ' ' . $p['candidate']; }
					}
					$sp_n = is_int($sp['pending']) ? $sp['pending'] : 0;
					$sp_class = $sp_critical ? 'text-danger' : ($sp_n > 0 ? 'text-warning' : 'text-muted');
					if ($sp_n > 0) {
						$mc_tone = $worse($mc_tone, $sp_critical ? 'bad' : 'warn');
						$mc_bits[] = $sp_n . ' security fix' . ($sp_n === 1 ? '' : 'es') . ' waiting' . ($sp_critical ? ' (' . count($sp_critical) . ' critical)' : '');
					}
					echo '<div class="small ' . $sp_class . '">Security fixes waiting: ' . (int)$sp_n
						. ($sp_critical ? ' (' . count($sp_critical) . ' critical: ' . $hr_str(implode(', ', array_slice($sp_critical, 0, 6)) . (count($sp_critical) > 6 ? ', ...' : '')) . ')' : '')
						. ', checked ' . $hr_str($sp_when)
						. ($sp['at_once_at'] !== '' ? '; a critical fix last installed at once ' . $hr_str($hr_when(strtotime($sp['at_once_at'])))
							. ($sp['at_once_outcome'] !== '' ? ' (' . $hr_str(str_replace('_', ' ', $sp['at_once_outcome'])) . ')' : '') : '')
						. ($sp['lists_error'] !== '' ? '; ' . $hr_str($sp['lists_error']) : '')
						. (!$sp['scheduled'] ? '; the hourly check is off' : '') . '</div>';
				}
			}
			$snr = $hr['services_needing_restart'] ?? null;
			if (is_array($snr) && $snr['services']) {
				// The reboot task's own rule: what only a reboot moves owes one,
				// and the task's words say what it is doing about it.
				$owing = RebootWhenQuietRunner::services_owing_reboot($hr, time());
				if ($owing['services'] && trim((string)$node->get('mgn_container_name')) === '') {
					$mc_tone = $worse($mc_tone, 'info');
					if ($hr['reboot_required'] !== true) { $mc_bits[] = 'reboot owed for services on old code'; }
					echo '<div class="small">On old code until a reboot: ' . $hr_str(implode(', ', $owing['services']))
						. ' <span class="text-muted">(since ' . $hr_str($hr_when((int)$owing['since'])) . ')</span></div>';
					if ($hr['reboot_required'] !== true) {
						echo '<div class="small text-muted">' . htmlspecialchars(ucfirst(RebootWhenQuietRunner::waiting_words($node))) . '.</div>';
					}
				}
				$rest = array_values(array_diff($snr['services'], $owing['services']));
				if ($rest) {
					// Restarted by the updates themselves or the hourly check.
					echo '<div class="small text-muted">Picks up updated code at its next restart: ' . $hr_str(implode(', ', $rest)) . '</div>';
				}
			}
			if (is_array($hr['os'])) {
				$ru = $hr['os']['release_upgrade'];
				if ($ru['offered'] !== 'unknown') {
					$checked = is_int($ru['checked_at']) ? $ru['checked_at'] : null;
					$stale = ($checked === null || $checked < time() - 7 * 86400);
					echo '<div class="small text-muted">Release upgrade: '
						. $hr_str($ru['offered'] === 'none' ? 'none offered' : $ru['offered'] . ' offered')
						. ' (checked ' . $hr_str($hr_when($checked))
						. ($stale ? '; Ubuntu re-checks only when someone logs in' : '') . ')</div>';
				}
			}
			$mc_body = ob_get_clean();
			if (!$mc_bits) {
				$mc_bits[] = 'Nothing needs doing · security updates last ran ' . $hr_when($hr['unattended_upgrades_last_run']);
			}
			$status_rows[] = array('title' => 'Machine', 'tone' => $mc_tone,
				'summary' => ucfirst(htmlspecialchars(implode(' · ', $mc_bits), ENT_NOQUOTES)), 'body' => $mc_body);
		}
		if ($status_data) {
		// Service, for a machine this plane reaches by probing it. The DNS boxes
		// and the mail relay carry no agent and host no site, so what their own
		// health document says about them is the only account of them there is.
		if (isset($status_data['status']) || isset($status_data['port_reachable'])) {
			ob_start();
			$probe_ok = isset($status_data['port_reachable']) || $status_data['status'] === 'ok';
			if (isset($status_data['port_reachable'])) {
				echo '<div class="mt-1"><span class="badge bg-success">Answering on port '
					. (int)$status_data['port_reachable'] . '</span></div>';
			} else {
				$svc_ok = ($status_data['status'] === 'ok');
				echo '<div class="mt-1"><span class="badge bg-' . ($svc_ok ? 'success' : 'warning') . '">'
					. htmlspecialchars((string)$status_data['status']) . '</span></div>';
			}
			$svc_bits = array();
			if (isset($status_data['source_ok'])) {
				$svc_bits[] = $status_data['source_ok'] ? 'site reachable' : 'site unreachable';
			}
			if (!empty($status_data['service_uptime_seconds'])) {
				$svc_bits[] = 'up ' . NodeMonitorHealth::humanize((int)$status_data['service_uptime_seconds']);
			}
			if (isset($status_data['probe_latency_ms'])) {
				$svc_bits[] = 'answered in ' . (int)$status_data['probe_latency_ms'] . 'ms';
			}
			if ($svc_bits) {
				echo '<div class="text-muted small mt-2">' . htmlspecialchars(implode(' · ', $svc_bits)) . '</div>';
			}
			$status_rows[] = array('title' => 'Service', 'tone' => $probe_ok ? 'ok' : 'warn',
				'summary' => isset($status_data['port_reachable']) ? 'Answering on port ' . (int)$status_data['port_reachable']
					: htmlspecialchars(ucfirst((string)$status_data['status']) . ($svc_bits ? ' · ' . implode(' · ', $svc_bits) : '')),
				'body' => ob_get_clean());
		}

		// Sealed-secret health. Counts only ride up in the status blob — never a
		// value. A dead operator credential or a re-mint awaiting acknowledgement
		// is fixed ON the node (the management node holds none of the node's keys),
		// so this links out to the node's own secrets page rather than acting here.
		if (isset($status_data['sealed_secrets']) && is_array($status_data['sealed_secrets'])) {
			$ss = $status_data['sealed_secrets'];
			$ss_attention = (int)($ss['dead_operator'] ?? 0) + (int)($ss['dead_needs_ack'] ?? 0);
			ob_start();
			if ($ss_attention > 0) {
				echo '<div class="mt-1"><span class="badge bg-warning">' . (int)$ss_attention . ' unreadable</span></div>';
				$ss_bits = array();
				if (!empty($ss['dead_operator'])) $ss_bits[] = (int)$ss['dead_operator'] . ' need re-entry';
				if (!empty($ss['dead_needs_ack'])) $ss_bits[] = (int)$ss['dead_needs_ack'] . ' need a re-mint OK';
				echo '<div class="text-muted small mt-2">' . htmlspecialchars(implode(' · ', $ss_bits)) . '</div>';
				$ss_site = rtrim((string)$node->get('mgn_site_url'), '/');
				if ($ss_site !== '') {
					echo '<div class="small mt-2"><a href="' . htmlspecialchars($ss_site . '/admin/admin_sealed_secrets')
						. '" target="_blank" rel="noopener">Fix on the node &rarr;</a></div>';
				}
			}
			$ss_body = ob_get_clean();
			$status_rows[] = array('title' => 'Stored secrets', 'tone' => $ss_attention > 0 ? 'warn' : 'ok',
				'summary' => $ss_attention > 0 ? (int)$ss_attention . ' unreadable' : 'All readable', 'body' => $ss_body);
		}

		// Vault key safety on the node's host: names only ride up. The reasons
		// (which device, which setting) stay on the node, in its admin notice.
		if (isset($status_data['vault_host']) && is_array($status_data['vault_host'])) {
			$vh = $status_data['vault_host'];
			$vh_unmet = (int)($vh['unmet'] ?? 0);
			$vh_unknown = (int)($vh['unknown'] ?? 0);
			$vh_names = array(
				'apcu_anonymous_shm'     => 'APCu on a file',
				'ram_store'              => 'RAM store not private',
				'coredumps_disabled'     => 'core dumps on',
				'exception_args_ignored' => 'exception traces carry arguments',
				'swap_off_or_encrypted'  => 'swap in the clear',
			);
			ob_start();
			if ($vh_unmet > 0) {
				$vh_bits = array();
				foreach ((array)($vh['unmet_checks'] ?? array()) as $check) {
					$vh_bits[] = $vh_names[(string)$check] ?? (string)$check;
				}
				echo '<div class="text-muted small mt-2">' . htmlspecialchars(implode(' · ', $vh_bits)) . '</div>';
			}
			if ($vh_unknown > 0) {
				$vh_unread = array();
				foreach ((array)($vh['unknown_checks'] ?? array()) as $check) {
					$vh_unread[] = $vh_names[(string)$check] ?? (string)$check;
				}
				echo '<div class="text-muted small mt-2">Could not be read: '
					. htmlspecialchars($vh_unread ? implode(' · ', $vh_unread) : $vh_unknown . ' check' . ($vh_unknown === 1 ? '' : 's')) . '</div>';
			}
			if ($vh_unmet > 0) {
				$vh_site = rtrim((string)$node->get('mgn_site_url'), '/');
				if ($vh_site !== '') {
					echo '<div class="small mt-2"><a href="' . htmlspecialchars($vh_site . '/admin/')
						. '" target="_blank" rel="noopener">Details on the node &rarr;</a></div>';
				}
			}
			$vh_body = ob_get_clean();
			// Unread checks are not a finding, but they are not a pass either:
			// neutral, never "Keys stay off the disk".
			if ($vh_unmet > 0) {
				$vh_tone = 'warn';
				$vh_summary = $vh_unmet . ' check' . ($vh_unmet === 1 ? '' : 's') . ' unmet';
			} elseif ($vh_unknown > 0) {
				$vh_tone = 'info';
				$vh_summary = $vh_unknown . ' check' . ($vh_unknown === 1 ? '' : 's') . ' could not be read';
			} else {
				$vh_tone = 'ok';
				$vh_summary = 'Keys stay off the disk';
			}
			$status_rows[] = array('title' => 'Vault key safety', 'tone' => $vh_tone,
				'summary' => $vh_summary, 'body' => $vh_body);
		}

		// Plugin checks the node records for fleet reporting (plugin.json
		// fleet_report). One that does not pass fails the node's badge; the
		// reason is the node's own sentence, so it is escaped like everything
		// else the node says.
		if (isset($status_data['plugin_checks']['checks']) && is_array($status_data['plugin_checks']['checks'])) {
			$pc_failing = JobCommandBuilder::plugin_checks_failing($status_data);
			$pc_total = count($status_data['plugin_checks']['checks']);
			ob_start();
			if (count($pc_failing)) {
				foreach ($pc_failing as $pc) {
					echo '<div class="small mt-2"><strong>' . htmlspecialchars($pc['plugin'] . ': ' . ($pc['label'] !== '' ? $pc['label'] : $pc['key']))
						. '</strong> (' . htmlspecialchars($pc['state']) . ')';
					if ($pc['reason'] !== '') {
						echo '<div class="text-muted" style="overflow-wrap:anywhere">' . htmlspecialchars($pc['reason']) . '</div>';
					}
					echo '</div>';
				}
			}
			$pc_checked = (string)($status_data['plugin_checks']['checked'] ?? '');
			if ($pc_checked !== '' && strtotime($pc_checked . ' UTC')) {
				echo '<div class="text-muted small mt-2">Checked on the node ' . htmlspecialchars(LibraryFunctions::time_ago(
					substr($pc_checked, 0, 19), $session->get_timezone())) . '</div>';
			}
			$pc_body = ob_get_clean();
			$status_rows[] = array('title' => 'Plugin checks', 'tone' => count($pc_failing) ? 'bad' : ($pc_total > 0 ? 'ok' : 'info'),
				'summary' => count($pc_failing) ? count($pc_failing) . ' not passing' : ($pc_total > 0 ? 'All ' . (int)$pc_total . ' passing' : 'None declared'),
				'body' => count($pc_failing) ? $pc_body : '');
		}

		// The site's plugins as its own registry records them (check_status,
		// agent 1.76.0): each switched on with its version, and how many are
		// installed and off. Rendered from the node's words, so each is held to
		// a plain name and version here.
		if (isset($status_data['plugins']) && is_array($status_data['plugins'])) {
			$pl_on = [];
			$pl_off = 0;
			foreach (array_slice($status_data['plugins'], 0, 100) as $pl) {
				if (!is_array($pl)) { continue; }
				$pl_name = preg_replace('/[^A-Za-z0-9._+-]/', '', (string)($pl['name'] ?? ''));
				if ($pl_name === '') { continue; }
				if (($pl['active'] ?? null) === true) {
					// What its host installer did here, where it declares one
					// (agent 1.120.0): installed, refused with its reason, failed,
					// queued or never run.
					$pl_inst = is_array($pl['installer'] ?? null) ? $pl['installer'] : null;
					$pl_on[$pl_name] = [preg_replace('/[^A-Za-z0-9._+-]/', '', (string)($pl['version'] ?? '')),
						preg_replace('/[^a-z]/', '', (string)($pl['status'] ?? '')),
						$pl_inst ? preg_replace('/[^a-z_]/', '', (string)($pl_inst['state'] ?? '')) : '',
						$pl_inst ? mb_substr((string)($pl_inst['reason'] ?? ''), 0, 240) : '',
						$pl_inst && ($pl_inst['queued'] ?? null) === true];
				} else {
					$pl_off++;
				}
			}
			ob_start();
			if (!$pl_on) {
				echo '<div class="mt-1 text-muted small">None switched on.</div>';
			} else {
				echo '<div class="small mt-1">';
				$pl_parts = [];
				foreach ($pl_on as $pl_name => $pl_v) {
					$pl_parts[] = htmlspecialchars($pl_name) . ($pl_v[0] !== '' ? ' <span class="text-muted">' . htmlspecialchars($pl_v[0]) . '</span>' : '')
						. (in_array($pl_v[1], ['error', 'stale'], true) ? ' <span class="badge bg-warning">' . htmlspecialchars($pl_v[1]) . '</span>' : '')
						. (($pl_v[2] ?? '') !== '' && $pl_v[2] !== 'installed' ? ' <span class="badge bg-warning">host setup: ' . htmlspecialchars(str_replace('_', ' ', $pl_v[2])) . '</span>' : '');
				}
				echo implode(' · ', $pl_parts) . '</div>';
				// A host installer that did not install says why, one line each.
				foreach ($pl_on as $pl_name => $pl_v) {
					if (($pl_v[2] ?? '') === '' || $pl_v[2] === 'installed') { continue; }
					$pl_say = array('refused' => 'not installed on this server', 'failed' => 'its last run failed', 'not_run' => 'not run here yet',
						'refused_untrusted' => 'refused: the installer is not a file this server runs as root', 'refused_unsigned' => 'refused: not a package we built',
						'missing' => 'refused: the declared installer is missing');
					echo '<div class="small text-muted mt-1">' . htmlspecialchars($pl_name) . ' host setup: ' . htmlspecialchars($pl_say[$pl_v[2]] ?? $pl_v[2])
						. ($pl_v[3] !== '' ? ' — ' . htmlspecialchars($pl_v[3]) : '') . (!empty($pl_v[4]) ? ' (a run is queued)' : '') . '</div>';
				}
			}
			if ($pl_off) {
				echo '<div class="small text-muted mt-1">' . (int)$pl_off . ' installed and switched off</div>';
			}
			$pl_stale = count(array_filter($pl_on, function ($v) { return in_array($v[1], array('error', 'stale'), true); }));
			$pl_unset = count(array_filter($pl_on, function ($v) { return ($v[2] ?? '') !== '' && $v[2] !== 'installed'; }));
			$detail_rows[] = array('title' => 'Plugins', 'tone' => $pl_unset ? 'warn' : 'info',
				'summary' => count($pl_on) . ' on' . ($pl_off ? ', ' . (int)$pl_off . ' off' : '')
					. ($pl_stale ? ' · ' . $pl_stale . ' flagged (stale: no longer in the release\'s plugin list)' : '')
					. ($pl_unset ? ' · ' . $pl_unset . ' whose host setup is not installed here' : ''),
				'body' => ob_get_clean());
		}

		// The site's themes from its own registry (check_status, agent 1.120.0).
		if (isset($status_data['themes']) && is_array($status_data['themes'])) {
			$th_active = '';
			$th_names = array();
			foreach (array_slice($status_data['themes'], 0, 100) as $th) {
				if (!is_array($th)) { continue; }
				$th_name = preg_replace('/[^A-Za-z0-9._+-]/', '', (string)($th['name'] ?? ''));
				if ($th_name === '') { continue; }
				$th_label = $th_name . (($th['version'] ?? '') !== '' ? ' ' . preg_replace('/[^A-Za-z0-9._+-]/', '', (string)$th['version']) : '');
				if (($th['active'] ?? null) === true) { $th_active = $th_label; } else { $th_names[] = $th_label; }
			}
			$detail_rows[] = array('title' => 'Themes', 'tone' => 'info',
				'summary' => ($th_active !== '' ? 'active: ' . $th_active : 'none active') . ' · ' . (count($th_names) + ($th_active !== '' ? 1 : 0)) . ' installed',
				'body' => $th_names ? '<div class="small text-muted mt-1">Also installed: ' . htmlspecialchars(implode(' · ', $th_names)) . '</div>' : '');
		}
		}

		// The site's error table over the last day, counted on the node by kind
		// (check_status's errors_24h, agent 1.127.0). Numbers only; the rows are a
		// Diagnostics question (log_table_tail, table errors).
		if (is_array($status_data) && is_array($status_data['errors_24h'] ?? null)) {
			$er_parts = array();
			foreach (JobCommandBuilder::LOG_ERROR_KINDS as $er_kind => $er_label) {
				if (isset($status_data['errors_24h'][$er_kind]) && is_numeric($status_data['errors_24h'][$er_kind])) {
					$er_parts[] = (int)$status_data['errors_24h'][$er_kind] . ' ' . strtolower($er_label);
				}
			}
			if ($er_parts) {
				$detail_rows[] = array('title' => 'Errors (24 h)', 'tone' => 'info',
					'summary' => implode(' · ', $er_parts),
					'body' => '<div class="small text-muted mt-1">Counted in the site\'s own error table. A script policy refusal is what a visitor\'s browser said the site\'s script policy stopped. A current release does not record scripts a browser extension added. Read the rows from Diagnostics, Logs.</div>');
			}
		}

		// What the site's scheduled tasks did, counted on the node (check_status's
		// cron_health, agent 1.150.1). Numbers only: which task, and what it
		// said, is on the site's own Scheduled Tasks page.
		$ch = is_array($status_data) ? ($status_data['cron_health'] ?? null) : null;
		if (is_array($ch) && is_int($ch['active'] ?? null)) {
			$ch_n = function ($k) use ($ch) { return is_int($ch[$k] ?? null) ? max(0, $ch[$k]) : 0; };
			$ch_parts = array($ch_n('active') . ' switched on');
			if ($ch_n('failing') > 0) { $ch_parts[] = $ch_n('failing') . ' failed on the last run'; }
			if ($ch_n('never_run') > 0) { $ch_parts[] = $ch_n('never_run') . ' never run'; }
			if ($ch_n('missing') > 0) { $ch_parts[] = $ch_n('missing') . ' with code the site no longer has'; }
			$detail_rows[] = array('title' => 'Site tasks', 'tone' => ($ch_n('failing') > 0 || $ch_n('missing') > 0) ? 'warn' : 'info',
				'summary' => implode(' · ', $ch_parts),
				'body' => '<div class="small text-muted mt-1">Counted in the site\'s own task list at the last status check. Which task, and what it said, is on the site\'s Scheduled Tasks page.</div>');
		}

		// How the site sends its mail (check_status's email, agent 1.139.0): its
		// settings as the node read them, each held to its shape on arrival and
		// again here, then escaped. Configuration only: no key, password or address.
		if (is_array($status_data) && is_array($status_data['email'] ?? null)) {
			$em_sd = JobResultProcessor::status_email($status_data['email']);
			if ($em_sd) {
				$detail_rows[] = array('title' => 'Email', 'tone' => (($em_sd['active'] ?? true) === false || !empty($em_sd['dry_run'])) ? 'warn' : 'info',
					'summary' => htmlspecialchars(JobResultProcessor::email_status_words($em_sd)),
					'body' => '<div class="small text-muted mt-1">The site\'s email settings as its last status check read them. Change them on the site\'s own settings page.</div>');
			}
		}

		// A fixed list of the site's own settings (check_status's settings, agent
		// 1.149.4): each held to its shape on arrival and again here, then
		// escaped. What is switched on that usually is not goes in the summary.
		if (is_array($status_data) && is_array($status_data['settings'] ?? null)) {
			$st_sd = JobResultProcessor::status_settings($status_data['settings'], $status_data['themes'] ?? null);
			if ($st_sd) {
				$st_flags = array();
				if (($st_sd['debug'] ?? null) === true) { $st_flags[] = 'debug mode is on'; }
				if (($st_sd['show_errors'] ?? null) === true) { $st_flags[] = 'errors are shown on screen'; }
				if (isset($st_sd['upgrade_source']) && !in_array($st_sd['upgrade_source'], array('unset', 'other'), true)) {
					$st_flags[] = 'takes releases from ' . ($st_sd['upgrade_source'] === 'ip' ? 'an IP address' : $st_sd['upgrade_source']);
				}
				$st_rows = '';
				foreach (JobResultProcessor::STATUS_SETTINGS as $st_name => $st_spec) {
					if (!array_key_exists($st_name, $st_sd)) { continue; }
					$st_rows .= '<tr><td>' . htmlspecialchars($st_spec[1]) . '</td><td>'
						. htmlspecialchars(JobResultProcessor::status_setting_words($st_name, $st_sd[$st_name])) . '</td></tr>';
				}
				$detail_rows[] = array('title' => 'Settings',
					'tone' => (($st_sd['debug'] ?? null) === true || ($st_sd['show_errors'] ?? null) === true) ? 'warn' : 'info',
					'summary' => htmlspecialchars($st_flags ? ucfirst(implode(', ', $st_flags)) : count($st_sd) . ' settings read'),
					'body' => '<table class="table table-sm mt-1 mb-1"><tbody>' . $st_rows . '</tbody></table>'
						. '<div class="small text-muted">A fixed list of the site\'s own settings as its last status check read them: '
						. 'on or off, a number, or one of a few known words. Never a setting that holds a key, an address or free text. '
						. 'Change them on the site\'s own settings page.</div>');
			}
		}

		// Reports the site's Mailbox could not read this week (mailbox_status's
		// unread_reports): counted only where our parser fell short, from the
		// newest answer of the last 8 days. A stranger can file such a report, so
		// every value is held to its shape and escaped.
		if (JobCommandBuilder::has_primitive($node, 'mailbox_status')) {
			$ur_last = JobResultProcessor::last_unread_reports($node);
			if ($ur_last) {
				$ur_n = JobResultProcessor::mailbox_unread_fell_short($ur_last['unread']);
				$detail_rows[] = array('title' => 'Mailbox', 'tone' => $ur_n > 0 ? 'warn' : 'info',
					'summary' => htmlspecialchars(JobResultProcessor::mailbox_unread_words($ur_last['unread'])),
					'body' => '<div class="small text-muted mt-1">From the <a href="/admin/server_manager/job_detail?job_id=' . (int)$ur_last['job']->key . '">mailbox status</a> asked '
						. htmlspecialchars($ur_last['job']->get_local('mjb_create_time', 'M j, g:i A')) . '. Ask again from Diagnostics, Mailbox.</div>');
			}
		}

		// The PHP the node runs, and whether old code still serves (check_status's php, agent 1.88.0;
		// fleet_security_patching WP1): a php-fpm whose binary an update replaced keeps serving the old
		// code until it is reloaded.
		$php_sd = (is_array($status_data) && is_array($status_data['php'] ?? null)) ? JobResultProcessor::status_php($status_data['php']) : null;
		if ($php_sd) {
			ob_start();
			$php_parts = array();
			foreach ($php_sd['packages'] as $p) {
				$php_parts[] = htmlspecialchars($p['name']) . ' <span class="text-muted">' . htmlspecialchars($p['version']) . '</span>';
			}
			echo '<div class="small mt-1">' . ($php_parts ? implode(' · ', $php_parts) : '<span class="text-muted">No PHP package reported</span>') . '</div>';
			foreach ($php_sd['fpm'] as $m) {
				$php_bin = htmlspecialchars($m['binary'] !== '' ? $m['binary'] : 'php-fpm');
				if ($m['running_current'] === false) {
					echo '<div class="mt-1"><span class="badge bg-danger">Old code serving</span> <span class="small">' . $php_bin
						. ' was replaced by an update after it started' . (is_int($m['started_at']) ? ' (' . $hr_str($hr_when($m['started_at'])) . ')' : '')
						. ' and has not been reloaded</span></div>';
				} elseif ($m['running_current'] === true) {
					echo '<div class="small text-muted mt-1">' . $php_bin . ' runs the installed binary</div>';
				} else {
					echo '<div class="small text-muted mt-1">' . $php_bin . ': whether it runs the installed binary could not be read</div>';
				}
			}
			// A site container has no Machine card: its updates are offered here (WP3). What it
			// installs lasts until its host replaces the container on a fresh base.
			if ($is_container_site && JobCommandBuilder::has_primitive($node, 'install_security_updates')) {
				$csu_ask = 'Install the security updates this site\'s container is waiting for, now?'
					. ' PHP is reloaded afterwards without dropping a request. What is installed lasts until the host'
					. ' replaces the container on a fresh base, which it does on its own the night a fix ships.';
				echo '<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
					. ' title="Run the container\'s automatic security updates now"'
					. ' data-jy-confirm="' . htmlspecialchars($csu_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionInstallSecurityUpdates">Install security updates now</button></div>';
			}
			// The versions are reference (Details); old code still serving is a
			// problem, and a container site's updates button lives here, so
			// either puts PHP among the Status rows.
			$php_old = count(array_filter($php_sd['fpm'], function ($m) { return $m['running_current'] === false; }));
			$php_version = '';
			foreach ($php_sd['packages'] as $p) {
				if (preg_match('/^(\d+\.\d+\.\d+)/', (string)$p['version'], $pm)) { $php_version = $pm[1]; break; }
			}
			$php_row = array('title' => 'PHP', 'tone' => $php_old ? 'bad' : 'info',
				'summary' => $php_old ? 'Old code serving: reload PHP' : htmlspecialchars($php_version !== '' ? 'PHP ' . $php_version : 'Version not reported'),
				'body' => ob_get_clean());
			if ($php_old || $is_container_site) {
				$status_rows[] = $php_row;
			} else {
				$detail_rows[] = $php_row;
			}
		}

		if (!empty($status_data['db_list']) && count($status_data['db_list']) > 1) {
			$detail_rows[] = array('title' => 'Databases', 'tone' => 'info',
				'summary' => htmlspecialchars(implode(', ', $status_data['db_list'])), 'body' => '');
		}
	}

	// ── Agent ──
	// How this management node reaches the machine, which is a different
	// question from whether the machine is well: whether the agent checks in,
	// what it runs, and what it watches on its own clock (its recipes). Keys and
	// pairing are managed on the API Keys tab.
	$agent_key = trim((string)$node->get('mgn_agent_public_key'));
	$recipes = AgentChannelEndpoint::recipes_of($node);
	if ($agent_key !== '' || count($recipes) > 0) {
		ob_start();
		echo '<div class="svm-grid">';
		$ag_tone = 'ok';
		$ag_bits = array();

		// Checking in
		$last_poll = $node->get('mgn_agent_last_poll');
		$quiet_time = $node->get('mgn_agent_quiet_time');
		$being_deleted = $quiet_time && (!$last_poll || $last_poll <= $quiet_time);
		$age = $last_poll ? time() - strtotime($last_poll . ' UTC') : null;
		if ($being_deleted) {
			$conn = array('Being deleted', 'secondary');
		} elseif ($age === null) {
			$conn = array('Has not checked in yet', 'warning');
		} elseif ($age < 900) {
			$conn = array('Connected', 'success');
		} elseif ($age < 7200) {
			$conn = array('Late to check in', 'warning');
		} else {
			$conn = array('Not checking in', 'danger');
		}
		$ag_tone = $worse($ag_tone, array('success' => 'ok', 'warning' => 'warn', 'danger' => 'bad', 'secondary' => 'info')[$conn[1]]);
		$ag_bits[] = $conn[0] . ($last_poll && $conn[1] !== 'success'
			? ' (last ' . LibraryFunctions::time_ago($last_poll, $session->get_timezone()) . ')' : '');
		echo '<div><div class="border rounded p-3 h-100">';
		echo '<div class="text-muted small text-uppercase mb-2">Connection</div>';
		echo '<div><span class="badge bg-' . $conn[1] . '">' . htmlspecialchars($conn[0]) . '</span></div>';
		echo '<div class="small text-muted mt-2">Last check-in: ' . ($last_poll
			? htmlspecialchars(LibraryFunctions::time_ago($last_poll, $session->get_timezone())) : 'never') . '</div>';
		if ($agent_key !== '') {
			$raw = base64_decode($agent_key, true);
			if ($raw !== false) {
				echo '<div class="small text-muted">Key <code>' . htmlspecialchars(AgentJoinRequest::display_fingerprint(AgentJoinRequest::fingerprint($raw))) . '</code></div>';
			}
		}
		$log_access = (string)$node->get('mgn_agent_log_access');
		if ($log_access !== '') {
			if (JobCommandBuilder::machine_has_no_site($node)) {
				echo '<div class="small text-muted">' . ($log_access === 'on'
					? 'It has no site, so this management node reads its host\'s logs; each site container\'s owner decides about that site.'
					: 'It has no site; its agent is too old to read its host\'s logs (agent 1.102.0).') . '</div>';
			} else {
				echo '<div class="small text-muted">Its owner ' . ($log_access === 'on' ? 'lets' : 'does not let') . ' this management node read its logs.</div>';
			}
		}
		echo '</div></div>';

		// Version
		$av = AgentVocabulary::version($node);
		$newest = AgentVocabulary::newest();
		echo '<div><div class="border rounded p-3 h-100">';
		echo '<div class="text-muted small text-uppercase mb-2">Version</div>';
		echo '<div class="fs-5 fw-semibold">' . ($av !== '' ? htmlspecialchars($av) : '<span class="text-muted fs-6">not reported</span>');
		if ($av !== '') {
			$ag_bits[] = 'version ' . $av;
		}
		if (AgentVocabulary::below_floor($node)) {
			$ag_tone = 'bad';
			$ag_bits[] = 'too old: update it';
			echo ' <span class="badge bg-danger">too old: update it</span>';
		} elseif ($av !== '' && $newest && version_compare($av, $newest, '<')) {
			echo ' <span class="badge bg-warning">' . htmlspecialchars($newest) . ' available</span>';
		} elseif ($av !== '' && $newest) {
			echo ' <span class="badge bg-success">current</span>';
		}
		echo '</div>';
		$trust = (string)$node->get('mgn_script_trust');
		if ($trust === 'unpublished_file') {
			$ag_tone = $worse($ag_tone, 'warn');
			$ag_bits[] = 'a script changed after the last publish';
			echo '<div class="mt-2"><span class="badge bg-warning">A script was changed here after the last publish</span></div>';
			echo '<div class="small text-muted mt-1">The agent will not run it as root until the next publish re-signs this site\'s tree.</div>';
			if ($node->get('mgn_script_trust_reason')) {
				echo '<div class="small text-muted mt-1">' . htmlspecialchars((string)$node->get('mgn_script_trust_reason')) . '</div>';
			}
		} elseif ($trust !== '' && $trust !== 'ok') {
			$ag_tone = 'bad';
			$ag_bits[] = $trust === 'untrusted_file' ? 'a script does not match its release' : 'cannot verify its scripts';
			echo '<div class="mt-2"><span class="badge bg-danger">' . ($trust === 'untrusted_file' ? 'A script on the node does not match its release' : 'Cannot verify its scripts') . '</span></div>';
			if ($node->get('mgn_script_trust_reason')) {
				echo '<div class="small text-muted mt-1">' . htmlspecialchars((string)$node->get('mgn_script_trust_reason')) . '</div>';
			}
			// The deployment files the node named, each with the repair: put the
			// release's own bytes back, keeping what is there for inspection.
			if ($trust === 'untrusted_file' && JobCommandBuilder::has_primitive($node, 'restore_release_file')) {
				$trust_files = NodeMonitorHealth::script_trust_files($node);
				// One job for all of them, on a node whose agent has the word: each
				// file back from the kept copy or this management node, asked for by
				// the hash the node's own manifest lists. The node's release_files
				// recipe does the same on its own clock; this is it now.
				if ($trust_files && JobCommandBuilder::has_primitive($node, 'repair_release_files')) {
					$confirm_all = 'Put every differing deployment file back to the bytes this node\'s signed release lists? '
						. 'Each file now on the node is kept for inspection. Nothing else is changed.';
					echo '<div class="small mt-2">'
						. '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . htmlspecialchars($confirm_all, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="' . htmlspecialchars('nodeActionRepairFiles', ENT_QUOTES, 'UTF-8') . '">Put them all back</button>'
						. ' <span class="text-muted">The node also does this itself within about twenty minutes (recipe release_files).</span>'
						. '<form id="nodeActionRepairFiles" method="post" action="' . htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
						. '<input type="hidden" name="action" value="repair_release_files">'
						. SmAdminCsrf::field() . '</form></div>';
				}
				if ($trust_files) {
					echo '<ul class="list-unstyled small mt-2 mb-0">';
					foreach ($trust_files as $i => $tf) {
						$form_id = 'nodeActionRestoreFile_' . $i;
						$confirm = 'Put ' . $tf . ' back to the bytes this node\'s installed release signed? '
							. 'The file now on the node is kept for inspection. Nothing else is changed.';
						echo '<li>' . htmlspecialchars($tf)
							. ' <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
							. ' data-jy-confirm="' . htmlspecialchars($confirm, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="' . htmlspecialchars($form_id, ENT_QUOTES, 'UTF-8') . '">Restore signed copy</button>'
							. '<form id="' . htmlspecialchars($form_id, ENT_QUOTES, 'UTF-8') . '" method="post" action="'
							. htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . '" hidden>'
							. '<input type="hidden" name="action" value="restore_release_file">'
							. '<input type="hidden" name="file" value="' . htmlspecialchars($tf, ENT_QUOTES, 'UTF-8') . '">'
							. SmAdminCsrf::field() . '</form></li>';
					}
					echo '</ul>';
				}
			}
		} elseif ($agent_key !== '') {
			echo '<div class="small text-muted mt-2">Its scripts verify against their signed release.</div>';
		}
		echo '</div></div>';

		// Release keys: whether the site and the agent trust the keys this
		// management node signs with (specs/release_key_rotation.md R6). One
		// sentence; the fingerprints themselves fold away.
		$trust_rows = ReleaseTrustView::reported($node->get('mgn_last_status_data'));
		if ($trust_rows) {
			$expected_trust = ReleaseTrustView::expected();
			$trust_differs = array();
			$trust_unknown = array();
			foreach ($trust_rows as list($trust_label, $trust_set)) {
				$st = ReleaseTrustView::standing($trust_set);
				if ($st === 'differs') { $trust_differs[] = strtolower($trust_label); }
				if ($st === 'unknown') { $trust_unknown[] = strtolower($trust_label); }
			}
			echo '<div class="svm-span-2"><div class="border rounded p-3 h-100">';
			echo '<div class="text-muted small text-uppercase mb-2">Release keys</div>';
			if ($trust_differs) {
				$ag_tone = 'bad';
				$ag_bits[] = 'release keys differ';
				echo '<div><span class="badge bg-danger">Differ</span> The ' . htmlspecialchars(implode(' and the ', $trust_differs))
					. ' trust' . (count($trust_differs) === 1 ? 's' : '') . ' different signing keys from this management node, so '
					. (count($trust_differs) === 1 ? 'it' : 'they') . ' may refuse its releases.</div>';
			} elseif ($trust_unknown || $expected_trust === null) {
				echo '<div class="small text-muted">Not compared: this management node has no key set to compare with.</div>';
			} else {
				echo '<div><span class="badge bg-success">Match</span> The site and the agent trust the keys this management node signs releases with.</div>';
			}
			// The fingerprints, for the day the keys are rotated: a short id of
			// each key, by job.
			$fp = function ($ids) { return htmlspecialchars(implode(', ', (array)$ids) ?: 'none'); };
			$fp_row = function ($label, $t) use ($fp) {
				$auth = is_array($t['authority'] ?? null)
					? $fp($t['authority']['release']) . ' / ' . $fp($t['authority']['statement']) : 'its current keys';
				return '<tr><td>' . htmlspecialchars($label) . '</td><td><code>' . $fp($t['release'] ?? array()) . '</code></td><td><code>'
					. $fp($t['statement'] ?? array()) . '</code></td><td><code>' . $auth . '</code></td></tr>';
			};
			echo '<details class="small mt-2"><summary class="text-muted" style="cursor:pointer;">Key fingerprints</summary>';
			echo '<div style="overflow-x:auto"><table class="table table-sm mb-1 mt-1"><thead><tr><th></th><th>Releases</th><th>Statements</th><th>May change keys</th></tr></thead><tbody>';
			foreach ($trust_rows as list($trust_label, $trust_set)) {
				echo $fp_row($trust_label, $trust_set);
			}
			if ($expected_trust !== null) {
				echo $fp_row('Expected', $expected_trust);
			}
			echo '</tbody></table></div>';
			echo '<div class="text-muted">The release key signs each release\'s files; the statement key signs its public record of what was released; '
				. 'the last column is the keys allowed to approve a change of keys.</div>';
			echo '</details>';
			echo '</div></div>';
		}

		// Recovery key: root's record of the site's backup recovery key beside
		// the site's own. Every restore and copy approval is sealed to the
		// record, so a site key that differs from it approves nothing until the
		// change is confirmed on the site with the previous key (agent 1.116.0).
		$rk_status = json_decode((string)$node->get('mgn_last_status_data'), true);
		$rk = is_array($rk_status) ? JobResultProcessor::status_recovery_key($rk_status['recovery_key'] ?? null) : null;
		if ($rk !== null) {
			$short = function ($f) { return $f ? htmlspecialchars(substr($f, 0, 16)) : 'none'; };
			echo '<div class="svm-span-2"><div class="border rounded p-3 h-100">';
			echo '<div class="text-muted small text-uppercase mb-2">Recovery key</div>';
			if ($rk['unusable']) {
				$ag_tone = 'bad';
				$ag_bits[] = 'recovery key record unusable';
				echo '<div><span class="badge bg-danger">Unusable</span> Root\'s record of this site\'s recovery key cannot be read, '
					. 'so no restore or copy of it can be approved. Fix it as root at the machine, then run '
					. '<code>joinery-agent recovery-key accept</code>.</div>';
			} elseif (!$rk['recorded'] && $rk['site_fingerprint'] !== null) {
				echo '<div class="small text-muted">Not recorded yet: the site\'s proven key <code>' . $short($rk['site_fingerprint'])
					. '</code> is recorded by the agent within a minute; refresh the status to see it.</div>';
			} elseif (!$rk['recorded']) {
				echo '<div class="small text-muted">Not recorded yet: the site has no proven recovery key, so nothing of it can be restored by approval.</div>';
			} elseif ($rk['site_fingerprint'] === null) {
				$ag_tone = $worse($ag_tone, 'warn');
				$ag_bits[] = 'no proven recovery key';
				echo '<div><span class="badge bg-warning text-dark">No site key</span> Root recorded <code>' . $short($rk['fingerprint'])
					. '</code>, but the site has no proven recovery key right now, so nothing of it can be restored by approval. '
					. 'If nobody here removed it, someone who can write the site\'s settings may have.</div>';
			} elseif ($rk['matches'] === false) {
				// A decline quiets the question for a day (the agent's
				// declineQuiet); after that the agent asks again.
				$rk_declined_quiet = $rk['declined_fingerprint'] !== null && $rk['declined_fingerprint'] === $rk['site_fingerprint']
					&& $rk['declined_time'] !== null && strtotime($rk['declined_time'] . ' UTC') + 86400 > time();
				$ag_tone = $worse($ag_tone, 'warn');
				$ag_bits[] = 'recovery key changed';
				echo '<div><span class="badge bg-warning text-dark">Changed</span> The site\'s recovery key ('
					. $short($rk['site_fingerprint']) . ') is not the one root recorded (' . $short($rk['fingerprint'])
					. '). Restores and copies of it wait until the change is confirmed on its Backups page with the previous key. '
					. 'If nobody here changed it, someone who can write the site\'s settings may have.'
					. ($rk_declined_quiet
						? ' The change was declined there at ' . htmlspecialchars($rk['declined_time']) . ' UTC; the agent asks again a day '
							. 'after the decline, or root accepts it sooner with <code>joinery-agent recovery-key accept</code>.'
						: ' A confirmation waits on its Backups page.')
					. '</div>';
			} elseif ($rk['matches'] === true) {
				echo '<div><span class="badge bg-success">Recorded</span> Restores and copies of this site are approved with the key root recorded: <code>'
					. $short($rk['fingerprint']) . '</code>, ' . htmlspecialchars($rk['how'] ?? 'recorded')
					. ($rk['pinned_time'] ? ', ' . htmlspecialchars($rk['pinned_time']) . ' UTC' : '') . '.</div>';
			} else {
				echo '<div class="small text-muted">The agent\'s report of root\'s record could not be read; refresh the status, or read it as root with '
					. '<code>joinery-agent recovery-key</code>.</div>';
			}
			echo '<div class="small text-muted mt-2">Reported by the node\'s own agent. On the management node itself, read it as root with <code>joinery-agent recovery-key</code>: its own web tier renders this page.</div>';
			echo '</div></div>';
		}

		// Recipes: what the agent checks and repairs on its own clock.
		$verdicts = AgentChannelEndpoint::recipe_verdicts_of($node);
		$recipe_words = array(
			'agent_supervision'  => 'The agent stays running',
			'certificate_expiry' => 'Certificates renew in time',
			'container_health'   => 'Site containers run and answer',
			'disk_headroom'      => 'The disk keeps free space',
			'fail2ban'           => 'fail2ban runs and bans',
			'mail_gateway'       => 'The mail apps gateway runs and answers',
			'release_files'      => 'Deployment files match the signed release',
			'service_health'     => 'Database, PHP and web server answer',
		);
		$mode_words = array('armed' => 'repairs', 'report-only' => 'reports only', 'not-applicable' => 'not here');
		echo '<div class="svm-span-2"><div class="border rounded p-3 h-100">';
		echo '<div class="text-muted small text-uppercase mb-2">What it watches</div>';
		$recipes_failing = array();
		$recipes_ok = 0;
		if (count($recipes) === 0) {
			echo '<div class="small text-muted">Nothing reported. An agent from 1.27.0 checks on its own clock and reports here.</div>';
		} else {
			echo '<table class="table table-sm mb-0 align-middle"><tbody>';
			foreach ($recipes as $name => $mode) {
				$v = $verdicts[$name] ?? '';
				$vcls = $v === 'pass' ? 'success' : ($v === 'fail' ? 'danger' : 'secondary');
				$vtext = $v === 'pass' ? 'OK' : ($v === 'fail' ? 'Failing' : ($mode === 'not-applicable' ? 'n/a' : 'not yet'));
				if ($v === 'fail') { $recipes_failing[] = $recipe_words[$name] ?? $name; }
				if ($v === 'pass') { $recipes_ok++; }
				echo '<tr><td>' . htmlspecialchars($recipe_words[$name] ?? $name) . ' <span class="small text-muted">'
					. htmlspecialchars($mode_words[$mode] ?? $mode) . '</span></td>'
					. '<td class="text-end"><span class="badge bg-' . $vcls . '">' . htmlspecialchars($vtext) . '</span></td></tr>';
			}
			echo '</tbody></table>';
			echo '<div class="small text-muted mt-2">Checked every ten minutes on the node. One that repairs acts after two failing checks in a row; '
				. 'one that keeps failing after three attempts opens a case.</div>';
		}
		echo '</div></div>';

		echo '</div>';
		echo '<div class="small mt-2"><a href="' . $base_url . '&tab=api_keys">Keys and pairing</a></div>';
		if ($recipes_failing) {
			$ag_tone = 'bad';
			$ag_bits[] = 'failing: ' . implode(', ', $recipes_failing);
		} elseif ($recipes_ok > 0) {
			$ag_bits[] = 'its ' . $recipes_ok . ' self-checks pass';
		}
		$status_rows[] = array('title' => 'Agent', 'tone' => $ag_tone,
			'summary' => htmlspecialchars(ucfirst(implode(' · ', $ag_bits))), 'body' => ob_get_clean());
	}

	// ── Setup: how far the site's setup wizard has got (SetupProgressView) ──
	if (($setup_row = SetupProgressView::row($node)) !== null) {
		$status_rows[] = $setup_row;
	}

	// ── Security ──
	// Who is knocking, and how the door is set. A container site's agent sees
	// neither; its host's node does.
	if ($hr && !(trim((string)$node->get('mgn_container_name')) !== '' && $hr['fail2ban_jails'] === 'unknown')) {
		ob_start();
		$sshd = $hr['sshd'];
		$pw = $sshd['password_authentication'];
		$rl = $sshd['permit_root_login'];
		// sshd refuses every account (DenyUsers *, what install.sh writes by
		// default): the password and root settings then let nobody in.
		$ssh_off = isset($sshd['deny_users']) && is_array($sshd['deny_users']) && in_array('*', $sshd['deny_users'], true);
		$sec_tone = 'ok';
		if ($ssh_off) {
			$sec_bits = array('SSH login is off for every account');
		} else {
			$sec_bits = array($rl === 'yes' ? 'root may sign in over SSH' : ($rl === 'unknown' ? 'root sign-in unknown' : 'root sign-in off'));
			if ($rl === 'yes') { $sec_tone = 'warn'; }
			if ($pw === 'yes') { $sec_tone = 'warn'; $sec_bits[] = 'SSH accepts passwords (keys only is safer)'; }
		}
		echo '<div class="svm-grid">';
		echo '<div class="svm-span-2"><div class="border rounded p-3 h-100">';
		echo '<div class="text-muted small text-uppercase mb-2">SSH</div>';
		echo '<div>Failed sign-ins, last 24 hours: <strong>' . $hr_str($hr['ssh_auth_failures_24h']) . '</strong></div>';
		echo '<div class="small text-muted">Bots try passwords against every public server all day; thousands a day is ordinary. fail2ban bans the persistent ones.</div>';
		if ($ssh_off) {
			echo '<div class="mt-1"><span class="badge bg-success">SSH login is off for every account</span></div>';
		} else {
			echo '<div class="mt-1">Passwords accepted: <span class="badge bg-' . ($pw === 'yes' ? 'warning' : ($pw === 'no' ? 'success' : 'secondary')) . '">' . $hr_str($pw) . '</span></div>';
			echo '<div class="mt-1">Root may sign in: <span class="badge bg-' . ($rl === 'yes' ? 'warning' : 'secondary') . '">' . $hr_str($rl) . '</span></div>';
		}
		// The effective settings a lockout turns on (sshd -T, compiled keys
		// only). Shown only when this node's report carries them.
		$more = array();
		if (isset($sshd['pubkey_authentication'])) { $more[] = 'Keys accepted: ' . $sshd['pubkey_authentication']; }
		if (isset($sshd['kbd_interactive_authentication'])) { $more[] = 'Keyboard-interactive: ' . $sshd['kbd_interactive_authentication']; }
		if (isset($sshd['max_auth_tries'])) { $more[] = 'Tries per connection: ' . (is_scalar($sshd['max_auth_tries']) ? $sshd['max_auth_tries'] : 'unknown'); }
		foreach (array('ports' => 'Port', 'allow_users' => 'Allowed users', 'allow_groups' => 'Allowed groups') as $k => $label) {
			if (!isset($sshd[$k])) { continue; }
			$v = $sshd[$k];
			$more[] = $label . ': ' . (is_array($v) ? ($v ? implode(', ', $v) : 'any') : 'unknown');
		}
		if (!$ssh_off && isset($sshd['deny_users']) && is_array($sshd['deny_users']) && $sshd['deny_users']) {
			$more[] = 'Refused users: ' . implode(', ', $sshd['deny_users']);
		}
		if ($more) {
			echo '<div class="small text-muted mt-2">' . htmlspecialchars(implode(' · ', $more)) . '</div>';
		}
		echo '</div></div>';

		echo '<div class="svm-span-2"><div class="border rounded p-3 h-100">';
		echo '<div class="text-muted small text-uppercase mb-2">fail2ban</div>';
		if ($hr['fail2ban_jails'] === 'unknown') {
			echo '<div class="text-muted">unknown</div>';
		} elseif (count($hr['fail2ban_jails']) === 0) {
			$sec_tone = 'warn';
			$sec_bits[] = 'fail2ban has no jails';
			echo '<span class="badge bg-warning">No jails</span>';
		} else {
			$banned = 0;
			foreach ($hr['fail2ban_jails'] as $jail) { $banned += is_int($jail['banned']) ? $jail['banned'] : 0; }
			$sec_bits[] = $banned . ' address' . ($banned === 1 ? '' : 'es') . ' banned by fail2ban';
			echo '<div><strong>' . (int)$banned . '</strong> address' . ($banned === 1 ? '' : 'es') . ' banned now, in '
				. count($hr['fail2ban_jails']) . ' jail' . (count($hr['fail2ban_jails']) === 1 ? '' : 's') . '</div>';
			$parts = array();
			foreach ($hr['fail2ban_jails'] as $jail) { $parts[] = $jail['name'] . ' ' . (is_scalar($jail['banned']) ? $jail['banned'] : '?'); }
			echo '<div class="small text-muted mt-2">' . htmlspecialchars(implode(' · ', $parts)) . '</div>';
		}
		echo '</div></div>';

		// The never-do list (NeverDoCheck, specs/node_unexplained_root.md § 5.1,
		// specs/never_do_false_alarms.md): the alarm, what nothing legitimate puts
		// on a machine, held until a person marks it safe; and the review list,
		// what can happen in ordinary operation, which raises nothing.
		if (JobCommandBuilder::has_primitive($node, 'never_do_check')) {
			$nd = NeverDoCheck::state($node);
			echo '<div class="svm-span-all"><div class="border rounded p-3 h-100">';
			echo '<div class="text-muted small text-uppercase mb-2">Security sentinel</div>';
			if ($nd === null) {
				echo '<div class="text-muted">Not checked yet: the machine is asked every five minutes.</div>';
			} else {
				$nd_alarm = $nd['alarm'];
				$nd_review = $nd['review'];
				$nd_at = (int)($nd['checked_at'] ?? 0);
				$nd_list = function (array $items) {
					echo '<ul class="small mt-2 mb-2">';
					foreach ($items as $u) {
						echo '<li>' . htmlspecialchars(NeverDoCheck::describe($u)) . ' <span class="text-muted">(first seen '
							. htmlspecialchars(gmdate('Y-m-d H:i', (int)$u['seen'])) . ' UTC)</span></li>';
					}
					echo '</ul>';
				};
				if ($nd_alarm) {
					$sec_tone = 'bad';
					$sec_bits[] = 'security alarm: ' . count($nd_alarm) . ' item' . (count($nd_alarm) === 1 ? '' : 's');
					echo '<div class="text-danger"><strong>Alarm: ' . count($nd_alarm) . ' item' . (count($nd_alarm) === 1 ? '' : 's')
						. '</strong>. Nothing Joinery, Ubuntu\'s own packages or a normal operator does puts this on a machine, '
						. 'and two checks in a row saw it.</div>';
					$nd_list($nd_alarm);
					$nd_ask = 'Mark these as safe? Only if you made every one of them yourself (a setuid program you built, say). '
						. 'Each stays quiet until its content changes, and the incident clears. '
						. 'If you did not make them, do not mark them safe: treat the machine as broken into.';
					echo '<button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . htmlspecialchars($nd_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionNeverDoAccept">Mark safe</button>';
					// A break-in means every secret the site stores has to be
					// treated as read: the node keeps the list of what to replace.
					$nd_site = rtrim((string)$node->get('mgn_site_url'), '/');
					if ($nd_site !== '') {
						echo '<div class="small mt-2">If this was a break-in, replace the site\'s stored secrets: <a href="'
							. htmlspecialchars($nd_site . '/admin/admin_sealed_secrets') . '" target="_blank" rel="noopener">'
							. 'the replacement list on the node &rarr;</a></div>';
					}
				} else {
					echo '<div>No alarm.</div>';
				}
				echo '<div class="mt-3"><strong>Changes to review</strong>';
				if ($nd_review) {
					$sec_bits[] = count($nd_review) . ' change' . (count($nd_review) === 1 ? '' : 's') . ' to review';
					echo ' <span class="text-muted small">(' . count($nd_review) . '; these can happen in ordinary operation, so they raise no incident)</span>';
					$nd_list($nd_review);
					$nd_clear = 'Clear the list? What the machine last reported becomes what is expected. Clear it once you know where each change came from.';
					echo '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 svm-fs-075"'
						. ' data-jy-confirm="' . htmlspecialchars($nd_clear, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="nodeActionNeverDoClear">Clear</button>';
				} else {
					echo '<span class="text-muted small">: nothing.</span>';
				}
				echo '</div>';
				$nd_base = is_array($nd['baseline'] ?? null) ? $nd['baseline'] : array();
				$nd_counts = array();
				foreach (array('ssh_keys' => 'SSH keys', 'accounts' => 'login accounts', 'sudoers' => 'sudoers files',
						'startup' => 'unit and cron files', 'ports' => 'listening ports') as $k => $label) {
					$nd_counts[] = count(is_array($nd_base[$k] ?? null) ? $nd_base[$k] : array()) . ' ' . $label;
				}
				echo '<div class="small text-muted mt-2">Expected: ' . htmlspecialchars(implode(' · ', $nd_counts))
					. '. Checked ' . ($nd_at ? htmlspecialchars(gmdate('Y-m-d H:i', $nd_at)) . ' UTC' : 'never')
					. (!empty($nd['partial']) ? '; the last check could not read everything, so its lists were not compared' : '')
					. (!empty($nd['accepted_at']) ? '; last marked safe ' . htmlspecialchars(gmdate('Y-m-d H:i', (int)$nd['accepted_at'])) . ' UTC' : '')
					. (!empty($nd['cleared_at']) ? '; last cleared ' . htmlspecialchars(gmdate('Y-m-d H:i', (int)$nd['cleared_at'])) . ' UTC' : '')
					. ((int)($nd['format'] ?? 2) < 2 ? '; this machine\'s release reports setgid programs and ld.so.preload as alarms, until it upgrades' : '')
					. (array_intersect(NeverDoCheck::ALARM_LISTS, (array)($nd['truncated'] ?? array()))
						? '; the machine cut an alarm list at ' . NeverDoCheck::MAX_ALARM . ' items, so some may not be shown' : '')
					. '.</div>';
			}
			echo '</div></div>';
		}
		echo '</div>';
		$status_rows[] = array('title' => 'Security', 'tone' => $sec_tone,
			'summary' => htmlspecialchars(ucfirst(implode(' · ', $sec_bits))), 'body' => ob_get_clean());
	} elseif (!$hr && JobCommandBuilder::has_agent_channel($node)) {
		$status_rows[] = array('title' => 'Security', 'tone' => 'info',
			'summary' => 'No host report yet: ' . htmlspecialchars(JobCommandBuilder::has_primitive($node, 'host_report')
				? 'one is queued on the status cadence; Refresh above asks for one now.'
				: AgentVocabulary::needs_newer_agent_text($node, ['host_report'])), 'body' => '');
	}

	// ── Encrypted data root card (specs/hosted_data_promise_disk_encryption.md) ──
	// Drawn now, shown under the Status box.
	ob_start();
	require(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/overview_encryption.php'));
	$encryption_html = ob_get_clean();

	// ── Incidents card ──
	// This node's incidents: every one that needs a person, then the newest
	// of the rest. Each links to its own page, where it is triaged. Whatever a
	// node said is escaped by IncidentViews; nothing it said is a link.
	$node_incident_rows = IncidentViews::for_node((int)$node->key);
	if (JobCommandBuilder::has_agent_channel($node) || count($node_incident_rows) > 0) {
		$inc_all = '<div class="small mt-2"><a href="' . htmlspecialchars(IncidentViews::LIST_URL . '?view=all&node=' . (int)$node->key) . '">All of this node\'s incidents</a></div>';
		if (count($node_incident_rows) === 0) {
			$inc_row = array('tone' => 'ok', 'summary' => 'None',
				'body' => '<p class="small text-muted mb-0">An incident opens when a recipe on the node gives up: three attempts in an hour '
					. 'and its check still fails. A check-only recipe opens one as soon as its check fails.</p>');
		} elseif ($node_incidents['needs_you'] > 0) {
			$n = $node_incidents['needs_you'];
			$inc_row = array('tone' => $node_incidents['critical'] > 0 ? 'bad' : 'warn',
				'summary' => $n . ' need' . ($n === 1 ? 's' : '') . ' you' . ($node_incidents['active'] > 0 ? ', ' . $node_incidents['active'] . ' still happening' : ''),
				// for_node lists the ones that need a person first: those alone here.
				'body' => IncidentViews::table(array_slice($node_incident_rows, 0, $n)) . $inc_all, 'open' => true);
		} else {
			$inc_row = array('tone' => 'ok', 'summary' => 'None open · ' . count($node_incident_rows) . ' recent, all handled',
				'body' => IncidentViews::table($node_incident_rows) . $inc_all);
		}
		// First: what a person owes something.
		array_unshift($status_rows, array('id' => 'node-incidents', 'title' => 'Incidents') + $inc_row);
	}

	// ── Recent jobs ──
	$overview_jobs = new MultiManagementJob(['deleted' => false, 'node_id' => $node->key, 'hide_routine' => true], ['mjb_management_job_id' => 'DESC'], 10);
	ob_start();
	echo '<table class="table table-striped table-sm mb-0">';
	echo '<thead><tr><th>ID</th><th>Type</th><th>Status</th><th>Created</th><th>Duration</th></tr></thead>';
	echo '<tbody>';
	$job_count = 0;
	$jobs_failed = 0;
	$job_newest = null;
	foreach ($overview_jobs as $oj) {
		$job_count++;
		$job_newest = $job_newest ?: $oj;
		if ($oj->get('mjb_status') === 'failed') { $jobs_failed++; }
		$oj_sc = match($oj->get('mjb_status')) {
			'completed' => 'success', 'failed' => 'danger', 'running' => 'primary',
			'cancelled' => 'secondary', default => 'warning',
		};
		$oj_dur = '';
		if ($oj->get('mjb_started_time') && $oj->get('mjb_completed_time')) {
			$d = strtotime($oj->get('mjb_completed_time')) - strtotime($oj->get('mjb_started_time'));
			$oj_dur = $d < 60 ? "{$d}s" : round($d / 60, 1) . 'm';
		} elseif ($oj->get('mjb_started_time')) {
			$d = time() - strtotime($oj->get('mjb_started_time'));
			$oj_dur = ($d < 60 ? "{$d}s" : round($d / 60, 1) . 'm') . '...';
		}
		echo '<tr>';
		echo '<td><a href="/admin/server_manager/job_detail?job_id=' . $oj->key . '">#' . $oj->key . '</a></td>';
		echo '<td>' . htmlspecialchars(str_replace('_', ' ', $oj->get('mjb_job_type'))) . '</td>';
		echo '<td><span class="badge bg-' . $oj_sc . '">' . htmlspecialchars($oj->get('mjb_status')) . '</span></td>';
		echo '<td>' . htmlspecialchars(LibraryFunctions::time_ago($oj->get('mjb_create_time'), $session->get_timezone())) . '</td>';
		echo '<td>' . $oj_dur . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
	echo '<div class="small mt-2"><a href="' . $base_url . '&tab=jobs">All jobs</a></div>';
	$jobs_body = ob_get_clean();
	$status_rows[] = array('title' => 'Recent jobs', 'tone' => 'info',
		'summary' => $job_newest
			? 'Last: ' . htmlspecialchars(str_replace('_', ' ', $job_newest->get('mjb_job_type')) . ', ' . $job_newest->get('mjb_status') . ', '
				. LibraryFunctions::time_ago($job_newest->get('mjb_create_time'), $session->get_timezone()))
				. ($jobs_failed ? ' · ' . $jobs_failed . ' of the last ' . $job_count . ' failed' : '')
			: 'None yet',
		'body' => $job_newest ? $jobs_body : '');

	// ── Backups: configured, running, and succeeding, in one line ──
	// The verdict is the one the backup incidents read (IncidentBackupVerdict
	// over NodeMonitorHealth::fleet_backup_health), so this row and the
	// incidents cannot disagree. A node with no site is not backed up and
	// gets no row.
	if (FleetBackupPolicy::is_eligible($node)) {
		$bk_policy = FleetBackupPolicy::for_node($node);
		$bk_target = JobCommandBuilder::get_target($node);
		$bk_link = '<div class="small mt-2"><a href="' . $base_url . '&tab=backups">Backups tab</a>: runs, storage, schedule and restores.</div>';
		$bk_where = $bk_target ? ' to ' . htmlspecialchars((string)$bk_target->get('bkt_name')) : '';
		$bk_when = $bk_policy['frequency'] === 'weekly'
			? 'weekly on ' . array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday')[(int)$bk_policy['day_of_week'] % 7]
			: 'daily';
		$bk_when .= ' at ' . FleetBackupPolicy::slot_time($bk_policy, (string)$node->get('mgn_slug'));
		if (empty($bk_policy['enabled'])) {
			$bk_row = array('tone' => 'warn', 'summary' => 'Switched off for this node: nothing is backed up',
				'body' => '<div class="small">Someone switched this node\'s scheduled backups off. Turn them back on from the Backups tab.</div>' . $bk_link);
		} elseif (!$bk_target) {
			$bk_row = array('tone' => 'bad', 'summary' => 'Not configured: no backup storage chosen',
				'body' => '<div class="small">Backups are scheduled ' . htmlspecialchars($bk_when) . ', but this node has no backup storage to send them to.</div>' . $bk_link);
		} else {
			$bk = IncidentBackupVerdict::for_node($node);
			$bk_kind = (string)($bk['kind'] ?? 'ok');
			if (!empty($bk['is_problem'])) {
				$bk_tone = in_array($bk_kind, array('failed', 'stopped'), true) ? 'bad' : 'warn';
			} else {
				$bk_tone = $node->get('mgn_last_backup_time') ? 'ok' : 'info';
			}
			$bk_body = '<div class="small">' . htmlspecialchars((string)($bk['detail'] ?? '')) . '</div>'
				. '<div class="small text-muted mt-1">Scheduled ' . htmlspecialchars($bk_when) . $bk_where
				. ($bk_target->get('bkt_enabled') ? '' : ' <span class="text-danger">(this storage is switched off)</span>') . '.</div>';
			if (!empty($bk['job_id'])) {
				$bk_body .= '<div class="small mt-1"><a href="/admin/server_manager/job_detail?job_id=' . (int)$bk['job_id'] . '">The run that failed</a></div>';
			}
			if (!$bk_target->get('bkt_enabled')) {
				$bk_tone = 'bad';
			}
			$bk_last = trim((string)$node->get('mgn_last_backup_time'));
			$bk_row = array('tone' => $bk_tone,
				'summary' => htmlspecialchars((string)($bk['label'] ?? 'Unknown'))
					. ($bk_last !== '' && $bk_kind !== 'ok' ? ' · last success ' . htmlspecialchars(LibraryFunctions::time_ago($bk_last, $session->get_timezone())) : '')
					. ($bk_last !== '' && $bk_kind === 'ok' ? ' ' . htmlspecialchars(LibraryFunctions::time_ago($bk_last, $session->get_timezone())) : '')
					. ' · ' . htmlspecialchars($bk_when) . $bk_where,
				'body' => $bk_body . $bk_link);
		}
		// Second, after Incidents.
		$bk_at = (isset($status_rows[0]['id']) && $status_rows[0]['id'] === 'node-incidents') ? 1 : 0;
		array_splice($status_rows, $bk_at, 0, array(array('title' => 'Backups') + $bk_row));
	} elseif (FleetBackupPolicy::not_included($node)) {
		// A server its owner added, managed for free: backups come with the
		// email and backups bundle, which its site does not have.
		$bk_at = (isset($status_rows[0]['id']) && $status_rows[0]['id'] === 'node-incidents') ? 1 : 0;
		array_splice($status_rows, $bk_at, 0, array(array('title' => 'Backups', 'tone' => 'info',
			'summary' => 'Not included: backups come with the email and backups bundle',
			'body' => '<div class="small">Its owner added this server for free management. This management node backs it up '
				. 'only while the email and backups bundle pays for its site; until then its site keeps its own backups.</div>')));
	}

	// ── The Status box: one line each, in the same order on every node so the
	// eye learns where to look; the dot's colour says which need a look. ──
	if ($status_rows) {
		$page->begin_box(['title' => 'Status']);
		$render_rows($status_rows);
		echo '<div class="small text-muted mt-2">Each line opens to the full account. A problem opens by itself.</div>';
		$page->end_box();
	}
	echo $encryption_html;

	// ── SSL Setup card ──
	// Skipped when the wire probe (mgn_cert_expiry_ts) has already proven a
	// SAN-matching cert is being kept current by a renewer other than certbot
	// (e.g. Caddy on the DNS nodes) — the "TLS cert: expires..." line above
	// already covers that case, and this card's "Provision SSL" button runs
	// certbot's Apache plugin, which doesn't apply to those nodes at all.
	$ssl_card_state  = $node->get('mgn_ssl_state');
	$ssl_card_domain = parse_url($node->get('mgn_site_url') ?: '', PHP_URL_HOST);
	$is_fqdn = $ssl_card_domain
		&& !filter_var($ssl_card_domain, FILTER_VALIDATE_IP)
		&& $ssl_card_domain !== 'localhost';

	// The machine's own report counts as much as the wire probe: a node that is
	// not monitored is never probed, and its site may serve a CA-signed
	// certificate all the same (the Status box's Certificates line shows it).
	$site_cert_served = false;
	if ($is_fqdn && $hr && is_array($hr['served_certificates'] ?? null)) {
		foreach ($hr['served_certificates'] as $c) {
			if (strtolower((string)($c['domain'] ?? '')) === strtolower($ssl_card_domain)
					&& empty($c['self_signed']) && (int)($c['days_left'] ?? -1) >= 0) {
				$site_cert_served = true;
				break;
			}
		}
	}

	if ($is_fqdn && $ssl_card_state !== 'active' && $node->is_operational() && !$node->get('mgn_cert_expiry_ts')
			&& !$site_cert_served) {
		$host_ip     = $node->get('mgn_host');
		require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));
		try {
			$resolved_ips = DnsResolver::getA($ssl_card_domain);
		} catch (DnsLookupException $e) {
			$resolved_ips = [];
		}
		$dns_resolves    = !empty($resolved_ips);
		$dns_matches     = $dns_resolves && (!$host_ip || in_array($host_ip, $resolved_ips, true));
		$no_host_ip      = !$host_ip;
		$can_provision   = ($dns_matches || $no_host_ip) && $ssl_card_state !== 'pending';

		$pageoptions = ['title' => 'SSL Setup'];
		$page->begin_box($pageoptions);

		// Failed alert with link to the last certificate-chain job
		if ($ssl_card_state === 'failed') {
			$ssl_job = ProvisionPendingSsl::latest_chain_job($node);
			echo '<div class="alert alert-danger mb-3">A previous SSL provisioning attempt failed.';
			if ($ssl_job) {
				echo ' <a href="/admin/server_manager/job_detail?job_id=' . $ssl_job->key . '" class="alert-link">Review the job output →</a>';
			}
			echo '</div>';
		}

		if ($ssl_card_state === 'pending') {
			$ssl_job = ProvisionPendingSsl::latest_chain_job($node);
			$ssl_job_failed = $ssl_job && $ssl_job->get('mjb_status') === 'failed';

			// "Pending" covers two very different situations: a job in flight,
			// and a job that already failed (the hourly-backoff retry hasn't
			// fired yet). The failed one needs to say so and offer an
			// immediate retry — while it waits, the domain may already point
			// here with HTTP redirecting to an HTTPS that cannot answer.
			if ($ssl_job_failed) {
				echo '<div class="alert alert-danger mb-3">The last SSL provisioning attempt for <strong>' . htmlspecialchars($ssl_card_domain) . '</strong> failed. '
					. 'It retries automatically with hourly backoff. '
					. '<a href="/admin/server_manager/job_detail?job_id=' . $ssl_job->key . '" class="alert-link">Review the job output →</a></div>';
				echo '<form method="post" action="' . $base_url . '">';
				echo '<input type="hidden" name="action" value="provision_ssl">';
				echo SmAdminCsrf::field();
				echo '<button type="submit" class="btn btn-primary btn-sm">Retry SSL now</button>';
				echo '</form>';
			} else {
				echo '<p class="mb-3">SSL provisioning is in progress for <strong>' . htmlspecialchars($ssl_card_domain) . '</strong>.</p>';
				if ($ssl_job) {
					echo '<p><a href="/admin/server_manager/job_detail?job_id=' . $ssl_job->key . '" class="btn btn-sm btn-outline-secondary">View certificate job #' . $ssl_job->key . '</a></p>';
				}
			}
		} else {
			echo '<p class="mb-3">No SSL certificate is configured for <strong>' . htmlspecialchars($ssl_card_domain) . '</strong>.</p>';

			// DNS check table
			echo '<div class="border rounded p-3 mb-3">';
			echo '<div class="text-muted small text-uppercase mb-2">DNS Check</div>';
			echo '<table class="table table-sm mb-0">';
			echo '<tr><th class="svm-w100 fw-normal text-muted">Domain</th><td><code>' . htmlspecialchars($ssl_card_domain) . '</code></td></tr>';
			if ($host_ip) {
				echo '<tr><th class="fw-normal text-muted">Expected</th><td><code>' . htmlspecialchars($host_ip) . '</code></td></tr>';
			}
			if ($dns_resolves) {
				$dns_icon = $dns_matches ? '<span class="text-success">✓ DNS is ready</span>' : '<span class="text-danger">✗ Doesn\'t match node host</span>';
				echo '<tr><th class="fw-normal text-muted">Resolved</th><td><code>' . htmlspecialchars(implode(', ', $resolved_ips)) . '</code> ' . $dns_icon . '</td></tr>';
			} else {
				echo '<tr><th class="fw-normal text-muted">Resolved</th><td><span class="text-danger">✗ DNS not resolving</span></td></tr>';
			}
			echo '</table>';
			if ($no_host_ip) {
				echo '<p class="text-muted small mt-2 mb-0">Node host IP is not configured — cannot verify DNS. Provision SSL anyway at your own risk.</p>';
			} elseif (!$dns_matches) {
				$hint = $dns_resolves
					? 'DNS has not propagated yet.'
					: 'This domain is not resolving.';
				echo '<p class="text-muted small mt-2 mb-0">' . $hint . ' Point your domain\'s A record to <code>' . htmlspecialchars($host_ip) . '</code> and wait for it to resolve here before provisioning SSL.</p>';
			}
			echo '</div>';

			// Action buttons
			echo '<div class="d-flex gap-2 align-items-center">';
			if ($can_provision) {
				echo '<form method="post" action="' . $base_url . '">';
				echo '<input type="hidden" name="action" value="provision_ssl">';
				echo SmAdminCsrf::field();
				echo '<button type="submit" class="btn btn-primary btn-sm">Provision SSL</button>';
				echo '</form>';
			} else {
				echo '<button class="btn btn-primary btn-sm" disabled title="DNS must resolve to the node host before provisioning SSL">Provision SSL</button>';
			}
			echo '<a href="' . $base_url . '&tab=overview" class="btn btn-outline-secondary btn-sm">Re-check DNS</a>';
			echo '</div>';
			if ($can_provision) {
				echo '<p class="text-muted small mt-2 mb-0">The node\'s agent (its host\'s, for a container) issues the certificate and serves HTTPS for this domain. A Docker host also retries on its own timer until DNS points here.</p>';
			}
		}

		$page->end_box();
	}

	// ── Connection Info (read-only summary; the address and site are in the header) ──
	ob_start();
	echo '<table class="table table-sm mb-0 align-middle">';
	echo '<tbody>';

	$conn_row = function($label, $value) {
		echo '<tr>';
		echo '<th class="text-muted fw-normal svm-w200">' . $label . '</th>';
		echo '<td>' . $value . '</td>';
		echo '</tr>';
	};

	$conn_row('SSH', '<code>' . htmlspecialchars($node->get('mgn_ssh_user')) . '@' . htmlspecialchars($node->get('mgn_host')) . ':' . intval($node->get('mgn_ssh_port') ?: 22) . '</code>');

	if ($node->get('mgn_container_name')) {
		$container_value = '<code>' . htmlspecialchars($node->get('mgn_container_name')) . '</code>';
		if ($node->get('mgn_container_user')) {
			$container_value .= ' <span class="text-muted">as ' . htmlspecialchars($node->get('mgn_container_user')) . '</span>';
		}
		$conn_row('Docker container', $container_value);
	}
	if ($node->get('mgn_web_root')) {
		$conn_row('Web root', '<code>' . htmlspecialchars($node->get('mgn_web_root')) . '</code>');
	}
	$target = JobCommandBuilder::get_target($node);
	if ($target) {
		$conn_row('Backup target',
			'<a href="/admin/server_manager/target_info?bkt_backup_target_id=' . $target->key . '">' . htmlspecialchars($target->get('bkt_name')) . '</a> <span class="text-muted">(' . htmlspecialchars(StorageProvider::label($target->get('bkt_provider'))) . ($target->get('bkt_enabled') ? '' : ', switched off') . ')</span>'
			. ' <a href="' . $base_url . '&tab=backups" class="small ms-1">Move</a>'
		);
	}
	// 'Elsewhere' says it is not hosted by us in its own label.
	$hosted_at = CloudAccounts::hosted_at($node);
	$hosted_known = CloudAccounts::hosted_at_known($node);
	$conn_row('Hosted at', htmlspecialchars(CloudAccounts::hosted_at_text($node))
		. (!$hosted_known ? ' <span class="text-muted">(nothing says where this machine runs; choose it under Edit Connection Settings)</span>'
			: (CloudAccounts::is_ours($node) || $hosted_at === CloudAccounts::EXTERNAL ? '' : ' <span class="text-muted">(not hosted by us)</span>')));
	if ($node->get('mgn_notes')) {
		$conn_row('Notes', nl2br(htmlspecialchars($node->get('mgn_notes'))));
	}
	foreach ($layers_detail as $layer_line) {
		$conn_row('Encryption', $layer_line);
	}

	echo '</tbody></table>';
	$detail_rows[] = array('title' => 'Connection', 'tone' => 'info',
		'summary' => htmlspecialchars(CloudAccounts::hosted_at_text($node))
			. ($target ? ' · backups to ' . htmlspecialchars((string)$target->get('bkt_name')) : ''),
		'body' => ob_get_clean());

	// ── Email setup that failed (hosting_after_purchase E2) ──
	// The hosted mail leg stops at failed; Retry starts it again from the
	// step after the last one that left something at the provider.
	$mail_provision = CustomerCloudProvision::latest_for_node($node->key);
	if ($mail_provision && (string)$mail_provision->get('cvp_mail_state') === 'failed') {
		$mail_h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$page->begin_box(['title' => 'Email setup']);
		echo '<p class="mb-1"><span class="badge bg-danger">Failed</span> This site\'s outbound email was not finished, so it cannot send '
			. '(its buyer cannot reset a password by email).</p>';
		echo '<p class="small mb-2"><strong>Why:</strong> ' . $mail_h($mail_provision->get('cvp_mail_error')) . '</p>';
		echo '<form id="nodeActionRetryMail" method="post" action="' . $mail_h($base_url) . '" hidden>'
			. '<input type="hidden" name="action" value="retry_hosted_mail">' . SmAdminCsrf::field() . '</form>';
		echo '<button type="button" class="btn btn-sm btn-outline-secondary" data-jy-submit="nodeActionRetryMail"'
			. ' data-jy-confirm="' . $mail_h('Retry the email setup for ' . $mail_provision->get('cvp_domain') . '? It carries on from the step '
			. 'after the last one that was finished; fix the cause first or it stops the same way.') . '">Retry email setup</button>';
		$page->end_box();
	}

	// ── AI credit (specs/hosted_ai_credit.md §3.8) ──
	// The site's own capped TrustedRouter key: its state, this month's spend
	// against free usage and bought credit, and the two operator acts.
	$ai_account = HostedAiCredit::account_for_node($node);
	if ($ai_account !== null) {
		$ai_h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$ai_state = (string)$ai_account->get('hai_state');
		$ai_badge = array(
			'pending'         => array('secondary', 'Waiting to be set up'),
			'key_created'     => array('secondary', 'Key made, not sent'),
			'settings_pushed' => array('info', 'Key sent to the site'),
			'done'            => array('success', 'Working'),
			'failed'          => array('danger', 'Failed'),
			'disabled'        => array('warning', 'Switched off (suspended)'),
			'removing'        => array('warning', 'Being closed: its key is deleted once TrustedRouter answers'),
			'removed'         => array('secondary', 'Closed'),
		)[$ai_state] ?? array('secondary', $ai_state);
		$page->begin_box(['title' => 'AI credit']);
		echo '<p class="mb-1"><span class="badge bg-' . $ai_badge[0] . '">' . $ai_h($ai_badge[1]) . '</span></p>';
		echo '<table class="table table-sm mb-2"><tbody>';
		echo '<tr><th>Spent this month</th><td>' . $ai_h(HostedAiCap::dollars($ai_account->spent_this_month())) . '</td></tr>';
		echo '<tr><th>Free usage this month</th><td>' . $ai_h(HostedAiCap::dollars((int)$ai_account->get('hai_allowance'))) . '</td></tr>';
		echo '<tr><th>Bought credit</th><td>' . $ai_h(HostedAiCap::dollars((int)$ai_account->get('hai_purchased')))
			. ' <span class="text-muted">(' . $ai_h(HostedAiCap::dollars($ai_account->unspent_purchased())) . ' unspent, what a refund is measured against)</span></td></tr>';
		if ((int)$ai_account->get('hai_owed') > 0) {
			echo '<tr><th>Owed from past months</th><td>' . $ai_h(HostedAiCap::dollars((int)$ai_account->get('hai_owed')))
				. ' <span class="text-muted">(spend past the cap; comes off the next free top-ups)</span></td></tr>';
		}
		echo '<tr><th>Cap at TrustedRouter</th><td>' . ($ai_account->get('hai_limit_set') === null ? '—'
			: $ai_h(HostedAiCap::dollars((int)$ai_account->get('hai_limit_set'))) . ' lifetime') . '</td></tr>';
		echo '<tr><th>Usage last read</th><td>' . ($ai_account->get('hai_usage_time') ? $ai_h($ai_account->get_local('hai_usage_time')) : 'not yet') . '</td></tr>';
		if (trim((string)$ai_account->get('hai_note')) !== '') {
			echo '<tr><th>Note</th><td>' . $ai_h($ai_account->get('hai_note')) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ($ai_state === 'failed') {
			echo '<form id="nodeActionRetryAi" method="post" action="' . $ai_h($base_url) . '" hidden>'
				. '<input type="hidden" name="action" value="retry_hosted_ai">' . SmAdminCsrf::field() . '</form>';
			echo '<button type="button" class="btn btn-sm btn-outline-secondary mb-2" data-jy-submit="nodeActionRetryAi"'
				. ' data-jy-confirm="' . $ai_h('Retry the AI credit setup? A fresh key is made and sent to the site; fix the cause first or it stops the same way.')
				. '">Retry AI setup</button>';
		}
		if (!in_array($ai_state, array('removed', 'removing'), true) && Access::decide('money:write', SessionControl::get_instance())) {
			$fw_ai = new FormWriterV2HTML5('form_hosted_ai_credit', ['action' => $base_url]);
			echo $fw_ai->begin_form();
			echo '<input type="hidden" name="action" value="hosted_ai_add_credit">' . SmAdminCsrf::field();
			$fw_ai->textinput('amount_usd', 'Add credit (dollars of AI spend)', ['helptext' => 'Negative takes credit off. Recorded on the ledger with the reason.']);
			$fw_ai->textinput('reason', 'Why');
			$fw_ai->submitbutton('btn_hosted_ai_add_credit', 'Add credit');
			echo $fw_ai->end_form();
		}
		$page->end_box();
	}

	// ── Suspension (a hosted site a customer bought) ──
	// Suspend stops the site (its container held, or its instance powered
	// off), closes its mail and emails the customer why; Unsuspend reverses it.
	$sus_provision = CustomerCloudProvision::latest_for_node($node->key);
	if ($sus_provision && $sus_provision->is_sold() && $sus_provision->is_operator_hosted() && !$sus_provision->is_pre_payment()) {
		$sus_row = HostedSuspension::open_for($sus_provision->key);
		$sus_h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$page->begin_box(['title' => 'Suspension']);
		if ($sus_row !== null) {
			$sus_by = new User((int)$sus_row->get('hsu_suspend_usr_user_id'), TRUE);
			// A Starter stop is a request: the badge says what the host answered.
			$sus_outcome = HostedSuspensions::hold_outcome($sus_row);
			$sus_badge = array(
				''        => array('danger', 'Suspended'),
				'held'    => array('danger', 'Suspended'),
				'asked'   => array('warning', 'Stop asked, not confirmed yet'),
				'refused' => array('warning', 'The host has not stopped it; asked again once an hour'),
			)[$sus_outcome];
			echo '<p class="mb-1"><span class="badge bg-' . $sus_badge[0] . '">' . $sus_h($sus_badge[1]) . '</span> since '
				. $sus_h($sus_row->get_local('hsu_suspend_time')) . ($sus_by->key ? ' by ' . $sus_h($sus_by->display_name()) : '') . '</p>';
			echo '<p class="mb-1"><strong>Reason:</strong> ' . $sus_h($sus_row->get('hsu_reason')) . '</p>';
			if ((int)$sus_row->get('hsu_hold_job_id')) {
				$sus_job = new ManagementJob((int)$sus_row->get('hsu_hold_job_id'), TRUE);
				echo '<p class="small mb-1">Container stop: <a href="/admin/server_manager/job_detail?job_id='
					. (int)$sus_job->key . '">job #' . (int)$sus_job->key . '</a> ' . $sus_h($sus_job->get('mjb_status')) . '</p>';
			}
			echo '<ul class="small text-muted mb-2">';
			foreach ($sus_row->steps() as $sus_step) {
				echo '<li>' . $sus_h($sus_step) . '</li>';
			}
			echo '</ul>';
			echo '<form id="nodeActionUnsuspend" method="post" action="' . $sus_h($base_url) . '" hidden>'
				. '<input type="hidden" name="action" value="unsuspend_site">' . SmAdminCsrf::field() . '</form>';
			echo '<button type="button" class="btn btn-sm btn-outline-secondary" data-jy-submit="nodeActionUnsuspend"'
				. ' data-jy-confirm="' . $sus_h('Unsuspend ' . $sus_provision->get('cvp_domain') . '? The site starts again, its mail is reopened, '
				. 'its backups and uptime checks are put back, and the customer is emailed.') . '">Unsuspend</button>';
		} else {
			echo '<p class="text-muted small mb-2">Suspend stops this site for abuse: '
				. ($sus_provision->is_container() ? 'its container is stopped and held on its host' : 'its instance is powered off')
				. ', its mail is closed, its backups and uptime checks are switched off, and the customer is emailed the reason. '
				. 'Nothing is deleted. The buyer\'s next hosted order is held for a person while it lasts.</p>';
			echo '<form id="nodeActionSuspend" method="post" action="' . $sus_h($base_url) . '" hidden>'
				. '<input type="hidden" name="action" value="suspend_site"><input type="hidden" name="reason" value="">'
				. SmAdminCsrf::field() . '</form>';
			echo '<button type="button" class="btn btn-sm btn-outline-danger"'
				. ' data-jy-prompt="' . $sus_h('Suspend ' . $sus_provision->get('cvp_domain') . '? Why? The customer is emailed this reason.') . '"'
				. ' data-jy-prompt-form="nodeActionSuspend" data-jy-prompt-field="reason"'
				. ' data-jy-confirm-label="Suspend" data-jy-confirm-style="danger">Suspend</button>';
		}
		if ($sus_provision->get('cvp_disputed_time')) {
			echo '<p class="small text-danger mt-2 mb-0">A payment for this site was disputed on '
				. $sus_h($sus_provision->get_local('cvp_disputed_time')) . '.</p>';
		}
		$page->end_box();
	}

	// ── Move to customer's Linode (a Managed site's node) ──
	// The check reads the operator's Linode account several times, so it runs
	// from the page once the tab has drawn rather than holding the page up.
	$xfer_provision = CustomerCloudProvision::latest_for_node($node->key);
	$xfer_row = $xfer_provision ? InstanceTransfer::latest_for_provision((int)$xfer_provision->key) : null;
	if ($xfer_row !== null && $xfer_row->state() === InstanceTransfer::STATE_CANCELED && !$xfer_provision->is_operator_hosted()) {
		$xfer_row = null;
	}
	// Sold sites only: a relay shard and an operator-account site copy are on our account too.
	// A Starter site has no server of its own to hand over; it moves by a site copy.
	$xfer_sold = $xfer_provision && $xfer_provision->is_sold() && !$xfer_provision->is_container();
	if ($xfer_sold && ($xfer_provision->is_operator_hosted() || $xfer_row !== null)) {
		$page->begin_box(['title' => 'Move to customer\'s Linode']);
		if ($xfer_row !== null && $xfer_row->state() !== InstanceTransfer::STATE_CANCELED) {
			echo '<p class="mb-2"><strong>' . htmlspecialchars($xfer_row->state_label()) . '</strong> &middot; '
				. '<a href="/admin/server_manager/transfers?itx_instance_transfer_id=' . (int)$xfer_row->key . '">open in the transfer queue</a></p>';
		}
		if ($xfer_provision->is_operator_hosted()) {
			$xfer_startable = $xfer_row === null || in_array($xfer_row->state(),
				array(InstanceTransfer::STATE_REQUESTED, InstanceTransfer::STATE_CANCELED, InstanceTransfer::STATE_DONE), true);
			echo '<p class="text-muted small mb-2">Hands this server — running, with its disks and addresses — to the customer\'s own '
				. 'Linode account. Linode bills them from then on; their mail and backups carry on through us.</p>';
			echo '<ul id="xferCheck" class="list-unstyled small mb-2" data-provision="' . (int)$xfer_provision->key . '">'
				. '<li class="text-muted">Checking&hellip;</li></ul>';
			echo '<button type="button" class="btn btn-sm btn-outline-secondary" id="xferRecheck">Re-check</button> ';
			if ($xfer_startable) {
				echo '<button type="button" class="btn btn-sm btn-primary" id="xferStart" disabled '
					. 'data-confirm="Start the move? The customer is emailed how to get ready and fetch their transfer code.">Start</button>';
			}
			echo '<p id="xferNotice" class="small mt-2 mb-0" role="status" aria-live="polite"></p>';
			?>
			<?php
		}
		$page->end_box();
	}

	// ── DNS publish box ──
	// Above Reverse DNS deliberately: a provider only accepts a PTR once the
	// forward record it names already resolves, so the forward record is the
	// step that comes first.
	// Settled, it is reference: a Details row. Otherwise it is work to do, shown here.
	if (!empty($dns_box)) {
		require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
		if ($dns_box['state'] === DnsPublishBox::STATE_ALL_GREEN) {
			ob_start();
			dns_publish_box_render($page, $dns_box);
			$dns_html = ob_get_clean();
			if (trim($dns_html) !== '') {
				$detail_rows[] = array('title' => 'DNS', 'tone' => 'ok', 'summary' => 'Records in place', 'body' => $dns_html);
			}
		} else {
			dns_publish_box_render($page, $dns_box);
		}
	}

	// ── Reverse DNS panel (cloud-born nodes only) ──
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeReverseDns.php'));
	// A machine managed elsewhere has its reverse DNS (and its DNS: the shell
	// builds no box for it) set from there.
	$rdns_provision = $node->agent_moved_away() !== null ? null : NodeReverseDns::provisionForNode($node);
	if ($rdns_provision) {
		$rdns_ip = (string)$rdns_provision->get('cvp_instance_ip');
		$rdns_ip6 = (string)$rdns_provision->get('cvp_instance_ipv6');
		// What each of the node's addresses answers now.
		$rdns_current = array();
		foreach (array_filter(array($rdns_ip, $rdns_ip6), 'strlen') as $rdns_address) {
			try {
				$rdns_current[$rdns_address] = implode(', ', DnsResolver::getPtr($rdns_address));
			} catch (Exception $e) {
				$rdns_current[$rdns_address] = '';
			}
		}
		$rdns_suggest = '';
		if ($node->get('mgn_site_url')) {
			$rdns_domain = parse_url($node->get('mgn_site_url'), PHP_URL_HOST);
			if ($rdns_domain) {
				$rdns_suggest = 'mail.' . preg_replace('/^www\./', '', $rdns_domain);
			}
		}

		ob_start();
		foreach ($rdns_current as $rdns_address => $rdns_names) {
			echo '<div class="mb-2"><span class="text-muted small">' . htmlspecialchars($rdns_address) . ' currently answers: </span>';
			echo '<code>' . htmlspecialchars($rdns_names ?: 'no PTR record') . '</code></div>';
		}
		if ($rdns_provision->is_transferred()) {
			echo '<p class="text-muted small mb-0">' . htmlspecialchars(NodeReverseDns::TRANSFERRED_MESSAGE) . '</p>';
		} else {
			echo '<p class="text-muted small mb-2">Sets the PTR through the cloud account that provisioned this node. A provider takes '
				. 'only a name that points at the address: ' . ($rdns_ip6 !== ''
					? 'to name ' . htmlspecialchars($rdns_ip) . ', the hostname\'s A record must point at it; to name '
						. htmlspecialchars($rdns_ip6) . ', its AAAA record. Naming both, ' . htmlspecialchars($rdns_ip6)
						. ' is left as it is when there is no such AAAA record.'
					: 'the hostname\'s A record must already point at ' . htmlspecialchars($rdns_ip) . '.') . '</p>';

			$fw_rdns = $page->getFormWriter('rdns_form', [
				'action' => $base_url . '&tab=overview',
				'values' => ['rdns_hostname' => $rdns_suggest],
			]);
			$fw_rdns->begin_form();
			$fw_rdns->hiddeninput('action', '', ['id' => 'rdns_action', 'value' => 'set_reverse_dns']);
			$fw_rdns->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
			$fw_rdns->textinput('rdns_hostname', 'Hostname', [
				'placeholder' => 'mail.example.com',
			]);
			// One address alone: after an IP swap the IPv4 keeps the name it
			// brought, and only the IPv6 is the site's to name.
			if ($rdns_ip6 !== '') {
				$fw_rdns->dropinput('rdns_addresses', 'Addresses', [
					'options' => [
						NodeReverseDns::ADDRESSES_BOTH => 'Both addresses',
						NodeReverseDns::ADDRESSES_IPV4 => $rdns_ip . ' only',
						NodeReverseDns::ADDRESSES_IPV6 => $rdns_ip6 . ' only',
					],
					'value' => NodeReverseDns::ADDRESSES_BOTH,
				]);
			}
			$fw_rdns->submitbutton('btn_rdns_set', 'Set Reverse DNS', ['class' => 'btn btn-sm btn-primary']);
			$fw_rdns->end_form();
		}
		$rdns_names = array_filter($rdns_current, 'strlen');
		$detail_rows[] = array('title' => 'Reverse DNS', 'tone' => 'info',
			'summary' => htmlspecialchars($rdns_names ? implode(' · ', array_unique($rdns_names)) : 'No PTR record'),
			'body' => ob_get_clean());
	} elseif (!CloudServerAdoption::refusals($node)) {
		// ── Cloud server panel: a node that joined from elsewhere has no record
		// of its server, so reverse DNS and an IP swap cannot reach it. ──
		// The daily transfer watch's match is shown when it has one; the
		// adoption itself asks the provider again and refuses a different answer.
		$adopt_seen = null;
		if ((int)$node->get('mgn_mtr_machine_transfer_id')) {
			$adopt_seen = new MachineTransfer((int)$node->get('mgn_mtr_machine_transfer_id'), TRUE);
			if (!$adopt_seen->key) {
				$adopt_seen = null;
			}
		}
		ob_start();
		echo '<p class="text-muted small mb-2">This management node has no record of the cloud server this node runs on, so its '
			. 'reverse DNS and an IP-swap switch-over are not available here. Adopting the server records it, when it is on '
			. 'the operator\'s cloud account or a connected one. Nothing on the server changes.</p>';
		if ($adopt_seen) {
			echo '<p class="small mb-2">The daily transfer watch matched it to <strong>' . htmlspecialchars((string)$adopt_seen->get('mtr_label'))
				. '</strong> (instance ' . htmlspecialchars((string)$adopt_seen->get('mtr_instance_id')) . ', '
				. htmlspecialchars((string)$adopt_seen->get('mtr_region')) . ', '
				. htmlspecialchars(CloudServerAdoption::account_name((string)$adopt_seen->get('mtr_account'))) . ').</p>';
			$adopt_question = 'Adopt ' . $adopt_seen->get('mtr_label') . ' (instance ' . $adopt_seen->get('mtr_instance_id')
				. ') as this node\'s cloud server? The provider is asked again first; a different answer adopts nothing.';
		} else {
			$adopt_question = 'Find this node\'s server by its address on the cloud accounts this management node holds, and adopt it '
				. 'if exactly one matches?';
		}
		?>
		<form method="post" action="<?php echo $base_url; ?>&amp;tab=overview" id="adopt_cloud_server_form" style="margin:0;">
			<input type="hidden" name="action" value="adopt_cloud_server">
			<input type="hidden" name="expect_instance" value="<?php echo htmlspecialchars($adopt_seen ? (string)$adopt_seen->get('mtr_instance_id') : ''); ?>">
			<?php echo SmAdminCsrf::field(); ?>
			<button type="button" class="btn btn-sm btn-outline-primary" data-jy-confirm="<?php echo htmlspecialchars($adopt_question, ENT_QUOTES); ?>" data-jy-submit="adopt_cloud_server_form">Adopt cloud server</button>
		</form>
		<?php
		$detail_rows[] = array('title' => 'Cloud server', 'tone' => 'info',
			'summary' => 'Not recorded here: reverse DNS and IP swap are off until it is adopted', 'body' => ob_get_clean());
	}

	// ── Details: reference and configuration, closed until asked for ──
	if ($detail_rows) {
		$page->begin_box(['title' => 'Details and configuration']);
		$render_rows($detail_rows);
		$page->end_box();
	}

	// Connection settings — open when arriving from the Actions menu (?edit=1), otherwise collapsed
	$edit_open = !empty($_GET['edit']);
	echo '<div id="connectionSettings"' . ($edit_open ? '' : ' hidden') . '>';

	$default_ssh_key = '/home/user1/.ssh/id_ed25519';

	$pageoptions = ['title' => 'Connection Settings'];
	$page->begin_box($pageoptions);

	$formwriter = $page->getFormWriter('node_form', [
		'model' => $node,
		'edit_primary_key_value' => $node->key,
	]);

	echo $formwriter->begin_form();
	echo '<input type="hidden" name="action" value="save_node">';
	echo SmAdminCsrf::field();

	$formwriter->textinput('mgn_name', 'Display Name *', [
		'placeholder' => 'e.g., Empowered Health Production',
		'validation' => ['required' => true, 'maxlength' => 100],
	]);

	$formwriter->textinput('mgn_slug', 'Slug *', [
		'placeholder' => 'e.g., empoweredhealthtn',
		'helptext' => 'Unique short identifier (lowercase, hyphens OK)',
		'validation' => ['required' => true, 'maxlength' => 50],
	]);

	$formwriter->textinput('mgn_host', 'SSH Host *', [
		'placeholder' => 'e.g., 23.239.11.53',
		'validation' => ['required' => true, 'maxlength' => 255],
	]);

	$formwriter->textinput('mgn_ssh_user', 'SSH User', [
		'placeholder' => 'root',
		'validation' => ['maxlength' => 50],
	]);

	$agent_managed = trim((string)$node->get('mgn_agent_public_key')) !== '';
	$formwriter->textinput('mgn_ssh_key_path', $agent_managed ? 'SSH Key Path' : 'SSH Key Path *', [
		'placeholder' => $default_ssh_key,
		'validation' => ['required' => !$agent_managed, 'maxlength' => 500],
	]);

	$formwriter->numberinput('mgn_ssh_port', 'SSH Port', [
		'placeholder' => '22',
		'min' => 1, 'max' => 65535,
	]);

	echo '<h6 class="text-muted mt-4 mb-3">Docker Settings <small>(leave blank for bare-metal servers)</small></h6>';

	$formwriter->textinput('mgn_container_name', 'Docker Container Name', [
		'placeholder' => 'e.g., empoweredhealthtn',
		'validation' => ['maxlength' => 100],
	]);

	$formwriter->textinput('mgn_container_user', 'Container User', [
		'placeholder' => 'e.g., www-data',
		'validation' => ['maxlength' => 50],
	]);

	echo '<h6 class="text-muted mt-4 mb-3">Joinery Paths</h6>';

	$formwriter->textinput('mgn_web_root', 'Web Root Path *', [
		'placeholder' => '/var/www/html/site/public_html',
		'validation' => ['required' => true, 'maxlength' => 500],
	]);

	$formwriter->textinput('mgn_site_url', 'Site URL', [
		'placeholder' => 'e.g., https://empoweredhealthtn.com',
		'validation' => ['maxlength' => 500],
	]);

	echo '<h6 class="text-muted mt-4 mb-3">Backup Settings</h6>';

	// Where the node's backups go is not a connection setting: it is moved
	// from the Backups tab, which keeps the old backups readable where they are.
	echo '<p class="small mb-3">Backup target: moved on the <a href="' . $base_url . '&tab=backups">Backups tab</a>.</p>';

	$formwriter->checkboxinput('mgn_delete_local_after_upload', 'Delete local backup after upload', [
		'checked' => $node->get('mgn_delete_local_after_upload'),
		'helptext' => 'Removes the local copy on this node after a successful cloud upload. Saves disk but leaves only the cloud copy.',
	]);

	echo '<h6 class="text-muted mt-4 mb-3">Management</h6>';

	$formwriter->checkboxinput('mgn_enabled', 'Enabled', [
		'checked' => $node->get('mgn_enabled'),
		'helptext' => 'Unticked, this management node stops looking after the node: it is left out of release rollouts, its incidents and uptime are not watched, '
			. 'and its scheduled backups, security checks and reboots do not run. The machine itself is not touched. Nothing turns it back on: tick it again when the node is ready.',
	]);

	$formwriter->checkboxinput('mgn_skip_joinery_checks', 'Skip Joinery-specific checks (for non-Joinery servers)', [
		'checked' => $node->get('mgn_skip_joinery_checks'),
		'helptext' => 'Hides Joinery-only tabs (Backups, Database, Updates). Use for servers not running the Joinery platform.',
	]);

	$formwriter->dropinput('mgn_cloud_account', 'Hosted at', [
		'options'  => CloudAccounts::form_choices(CloudAccounts::hosted_at_known($node)),
		'value'    => CloudAccounts::hosted_at_known($node) ? CloudAccounts::normalize_hosted_at($node->get('mgn_cloud_account')) : '',
		'helptext' => 'Where the machine runs. A machine in one of our accounts is removed for good only once it is deleted at the provider; '
			. 'one hosted elsewhere keeps running and is simply no longer managed. A site placed on a server is hosted where its server is, whatever this says.',
	]);

	$formwriter->dropinput('mgn_alerts', 'Alerts', [
		'options'  => ManagedNode::ALERTS,
		'value'    => isset(ManagedNode::ALERTS[(string)$node->get('mgn_alerts')]) ? (string)$node->get('mgn_alerts') : '',
		'helptext' => 'Whether the superadmins get a bell and an email when an incident opens on this node. Incidents open either way and wait in the incident inbox. '
			. 'This node\'s alerts are ' . ($node->sends_alerts() ? 'on' : 'off') . ' now.',
	]);

	if ($node->hosts_site()) {
		$formwriter->numberinput('mgn_rollout_order', 'Deploy order', [
			'value'    => $node->get('mgn_rollout_order'),
			'min'      => 1,
			'max'      => 99999,
			'helptext' => 'Where this node comes when a release is rolled out: lower numbers first, one node at a time. '
				. 'Leave empty to come after every numbered node. Give the node you would least mind breaking the lowest number.',
		]);
	}

	echo '<h6 class="text-muted mt-4 mb-3">Uptime Monitoring</h6>';

	$formwriter->checkboxinput('mgn_uptime_enabled', 'Monitor uptime', [
		'checked' => $node->get('mgn_uptime_enabled'),
		'helptext' => 'When checked, the site is polled on every cron tick (~15 min). Down/recovered transitions trigger an email alert.',
	]);

	$uptime_check_type = $node->get('mgn_uptime_check_type') ?: 'http_status';
	$formwriter->dropinput('mgn_uptime_check_type', 'Check type', [
		'options' => [
			'api'         => 'API probe (authenticated /api/v1/management/stats)',
			'http_status' => 'HTTP status (plain GET, any 2xx/3xx is up)',
			'tcp_port'    => 'TCP port (connection accepted means up)',
		],
		'value'    => $uptime_check_type,
		'helptext' => 'API probe gives richer info but requires API keys — without them the check cannot conclude and the node is reported as misconfigured. TCP port suits services with no web endpoint, such as a mail relay. When "Skip Joinery-specific checks" is on, an API probe falls back to HTTP status; an explicitly chosen HTTP or TCP check is left alone.',
		'visibility_rules' => [
			'mgn_uptime_tcp_port' => ['tcp_port'],
		],
	]);

	$formwriter->numberinput('mgn_uptime_tcp_port', 'TCP port', [
		'value'    => (int)$node->get('mgn_uptime_tcp_port') ?: '',
		'min'      => 1,
		'max'      => 65535,
		'helptext' => 'Port to connect to on this node\'s host address. 25 for an inbound mail relay.',
	]);

	$formwriter->numberinput('mgn_uptime_interval_seconds', 'Check interval (seconds)', [
		'value'    => (int)$node->get('mgn_uptime_interval_seconds') ?: 300,
		'min'      => 0,
		'helptext' => 'How often this node is probed, independent of how often cron runs. 0 probes on every cron pass.',
	]);

	$formwriter->textbox('mgn_notes', 'Notes', ['rows' => 3]);

	$formwriter->submitbutton('btn_submit', 'Save Changes');
	echo $formwriter->end_form();

	$page->end_box();
	echo '</div>'; // end connectionSettings

// The tab's script: its Actions menu, Remove and live checks.
echo PageScript::src('plugins/server_manager/assets/js/node-overview.js');
