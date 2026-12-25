<?php
/**
 * NodeDetailActions — the POST action dispatch for the node detail page.
 *
 * Every state-changing button on /admin/server_manager/node_detail posts here
 * (through the thin shell view). One entry point gives three things the inline
 * handlers could not:
 *
 *   - CSRF once, for every action. The token is validated a single time before
 *     any handler runs, so every action is covered (the inline version only
 *     guarded delete_node).
 *   - Uniform error handling (R-3). A builder that throws produces a user-facing
 *     message and a redirect back to the right tab — never an unhandled 500.
 *     Only check_status lacked a try/catch before; now none can.
 *   - The handlers out of the render path, leaving the shell to load the node,
 *     pick the tab, and include the tab partial.
 *
 * dispatch() returns the redirect URL for a handled action, or null when there
 * is no known action (the shell then renders the page). The shell owns the
 * actual header()/redirect — logic files never exit().
 *
 * @version 1.124 - a site copy's move and its start tried again say what follows where the copy starts first, and the
 *                  start tried again takes the DNS token its records still need
 * @version 1.123 - saving the API credential and disconnecting the agent say what follows: no job goes over SSH or the API
 * @version 1.122 - a token typed to move the address through the proxy is held as the records move, for moving them back
 * @version 1.121 - php_sandbox, the switch for a machine's PHP fence, is gone
 * @version 1.120 - agent_left_accept on a server its owner added records that its owner disconnected it
 * @version 1.119 - agent_left_accept: a person says the agent's unasked goodbye was theirs (level 10), recorded
 *                  with their name in the incident's history and the error log
 * @version 1.118 - saving Connection Settings records that a person chose Hosted at; "Not recorded" saves nothing
 * @version 1.118 - php_sandbox_status and php_sandbox: the Overview tab's PHP fence details and its switch (agent 1.155.0)
 * @version 1.117 - top_processes: the Diagnostics tab's Busiest programs button (agent 1.153.0)
 * @version 1.116 - kernel_module: the Diagnostics tab's Kernel module field (agent 1.152.0)
 * @version 1.115 - the settings form saves Deploy order (mgn_rollout_order); a publish reads the node boxes
 * @version 1.114 - publish_upgrade reads the two stage boxes (StagedRolloutRunner::posted_stages)
 * @version 1.113 - the disable_root_login action is gone (specs/remove_emergency_root_access.md)
 * @version 1.113 - package_signatures: the Diagnostics tab's Package signatures button
 * @version 1.112 - vault_unlocker_counts: the Diagnostics tab's Vault counts button
 * @version 1.111 - update_database: the Actions menu's Run Database Update, the site's schema pass alone
 * @version 1.110 - site_validations: the Diagnostics tab's Validations button, at most once in ten minutes
 * @version 1.109 - unit_journal takes a window (ago_minutes, window_minutes) and a count
 * @version 1.108 - a switch-over's DNS token is typed once: held sealed from the first press, used by the presses
 *                  after it, erased when the switch-over is kept or gone back from
 * @version 1.107 - follow_plane_upgrade_source: Take releases from here on the Updates tab
 * @version 1.106 - switching a node's Joinery checks on gives it its backup folder where it has none
 * @version 1.105 - Retry Install re-images the server with a new first boot (ProvisionCustomerCloud::retry_install); no install job
 * @version 1.104 - log_table_tail passes older_than_hours (specs/agent_words_outbox_email_window.md WP1)
 * @version 1.103 - use_reported_site_domain: the site address follows the domain the site's agent reports (Update the address)
 * @version 1.102 - mail_log_summary, from the Logs box's Mail received buttons (hours 24 or 168)
 * @version 1.101 - retry_hosted_ai and hosted_ai_add_credit: the node page's AI credit box (specs/hosted_ai_credit.md)
 * @version 1.100 - quiet_check: is anyone busy on the machine, asked from the Diagnostics tab
 * @version 1.99 - auto_reboot: when the Reboot When Quiet task may reboot this machine (specs/automatic_reboot_when_quiet.md WP4)
 * @version 1.98 - log_table_tail passes kind (the error table's kinds)
 * @version 1.97 - retry_hosted_mail: a failed hosted email setup starts again (hosting_after_purchase E2)
 * @version 1.96 - Hide, Permanently Delete Site (not held) and Remove Permanently refuse while the hosting still bills (hosting_after_purchase B10)
 * @version 1.95 - bring_back_hosted: a held Starter site started again after a late payment (HostedLateReturn, O3)
 * @version 1.94 - decommission_node on a held Starter site marked ready to remove: level 10, the host's hold
 *                is the gate (hosting_paid_launch B1)
 * @version 1.93 - suspend_site and unsuspend_site: Suspend and Unsuspend a hosted site (HostedSuspensions, hosting_launch S6);
 *                hold_container start and recreate_site are refused for a suspended site (reviewer2 B2)
 * @version 1.92 - mail_test_send, from a mailbox domain answer's Send test message button
 * @version 1.91 - mailbox_status, with an optional domain, in place of spam_learning_status
 * @version 1.90 - Retry install on a Starter site's node puts its paid row back to ready (ProvisionStarterSites::retry)
 * @version 1.89 - never_do_accept marks only the alarm safe, remembered by path and content; never_do_clear clears
 *                 the review list (specs/never_do_false_alarms.md)
 * @version 1.88 - log_table_tail passes event and hours (the Vault windows button, agent_event_log_filter.md)
 * @version 1.87 - never_do_accept says Marked safe
 * @version 1.86 - never_do_accept: the never-do check's held changes accepted as the person's own (level 10)
 * @version 1.85 - v1_census removed with the v1 code
 * @version 1.84 - v1_census: what a site still holds on an old X25519 key (Diagnostics; agent 1.103.0; TEMPORARY)
 * @version 1.83 - relay_status: this site's view of its mail relay (Diagnostics; agent 1.101.0)
 * @version 1.82 - largest_files: a site's biggest files, by name (Diagnostics; agent 1.100.0, behind the log switch)
 * @version 1.81 - site_converger: a machine reads whether one of its site containers' converger is running (Diagnostics)
 * @version 1.80 - refresh_status: one Refresh on the node page queues the check_status and the host_report the node
 *                 offers, and returns to the page
 * @version 1.79 - copy_new_server no longer reads a copy_data_root_encrypted field: the Copy tab decides the layer
 *                 (SiteCopyRunner::copy_encryption()) and renders no such tick (reviewer2 F3 on B114)
 * @version 1.78 - disable_root_login (agent 1.95.0): root SSH login off for good, through the machine's own agent
 * @version 1.77 - Retry Install on a box whose password is kept for the beta says so, and names the holder's Retire (reviewer2 B2)
 * @version 1.76 - the node API secret is stored sealed (ManagedNode::set_api_secret_key())
 * @version 1.75 - set_reverse_dns names the address the form chose: both, the IPv4 alone or the IPv6 alone (B70)
 * @version 1.74 - edge_vs_origin (EdgeOriginProbe, run here, no agent), net_health and web_workers (agent 1.93.0)
 * @version 1.73 - site_log_count: the Logs box's 'Count problem lines since' form posts here; the time is UTC
 * @version 1.72 - the settings form saves mgn_rollout_first (Test releases here first) on a node that hosts a site
 * @version 1.71 - set_reverse_dns says every address it named, and any it left with why (NodeReverseDns::summary, B33)
 * @version 1.70 - set_reverse_dns is refused for a node whose agent moved away (ManagedNode::agent_moved_away())
 * @version 1.69 - publish_upgrade's Apply and publish button queues the apply with the publish to follow it
 *                (ApplyAndPublish); the plain publish goes through ApplyAndPublish::queuePublish()
 * @version 1.68 - refresh_site_containers: a container host's nightly replacement of its site containers, now
 *                (agent 1.88.0; fleet_security_patching WP4)
 * @version 1.67 - install_security_updates: the nightly security updates, now (agent 1.87.0)
 * @version 1.66 - site_state_report: what the machine's site state directories hold (agent 1.86.0)
 * @version 1.65 - copy_retry_settle: let go of the old server again after a DNS switch's settle stopped
 * @version 1.64 - recreate_site: replace one site's container on its host with a new one on the host's current
 *                base image (specs/multi_tenant_host_hardening.md D9)
 * @version 1.63 - repair_release_files: every differing deployment file put back in one job (agent 1.79.0)
 * @version 1.62 - Hide from Dashboard calls ManagedNode::hide(), which keeps the node's cloud server recorded (B71)
 * @version 1.61 - the settings form saves mgn_alerts (whether this node's incidents notify anyone)
 * @version 1.60 - listening_sockets, container_inventory, spam_learning_status and reboot_machine (agent 1.76.0)
 * @version 1.59 - retry_install is refused only when this plane no longer holds the install password, for any
 *                shape: a failed install keeps it (B37: a bare-metal install that never reached its server was
 *                refused on the old belief that its setup turned password login off); data_root_enrol is refused
 *                while this holder takes no new enrolments (B22); restore_chain is refused for a run no Prepare
 *                has put on the node (B39)
 * @version 1.58 - the encrypted data root (specs/hosted_data_promise_disk_encryption.md WP2, WP8):
 *                data_root_enrol queues its enrolment here, data_root_unlock keeps the value a person
 *                worked out in their browser for the locked machine's next ask, data_root_escrow_retire
 *                stops holding its key
 * @version 1.57 - publish_upgrade on this management node itself is refused while its repositories have uncommitted work
 * @version 1.56 - restore_release_file: put a deployment file back to the bytes the node's release signed
 * @version 1.55 - publish_upgrade records deploy_all on the job when the management node publishes itself
 * @version 1.54 - data_root_migrate: move this host's data onto its data root (one_data_root WP4)
 * @version 1.53 - move_to_plane: ask another management node to adopt this node's machine (API Keys tab)
 * @version 1.52 - Remove from Dashboard is Hide from Dashboard; restore_node (Restore to Dashboard); purge_node is
 *                Remove Permanently, from a live or hidden node, through NodeRemoval's guards
 * @version 1.51 - move_backup_storage: a node's new backups move to another target (a new storage space) and
 *                its old space drains; the hard-delete guard counts what the node's spaces hold; the target is
 *                no longer a connection setting
 * @version 1.50 - a node is not newly pointed at a switched-off or deleted backup target; keeping its own is fine
 * @version 1.49 - adopt_cloud_server: record the running cloud server a joined node runs on
 *                 (test_cloud_account_and_prod_management WP9)
 * @version 1.50 - the switch by DNS takes the token for the site's zone at its host (any DNS driver), when it moves,
 *                goes back and is kept; a copy onto a host says whether its source is alive
 *                (specs/site_copy_anything_to_anything.md D1, D5)
 * @version 1.49 - copy_new_server reads the region and size fields of the chosen account's provider
 *                (specs/site_copy_anything_to_anything.md D2)
 * @version 1.48 - copy_new_server passes the ticked root SSH keys and the fingerprints shown (specs/site_copy.md WP15)
 * @version 1.47 - site_limits: change a site's memory, CPU ceiling and disk allowance on this host
 *                 (multi_tenant_docker_hosts WP6)
 * @version 1.46 - outbound_limits: turn this machine's outbound limits on or off, or set their figures
 *                 (node_outbound_and_transfer WP5)
 * @version 1.45 - hold_container: hold a site on this host stopped, with the reason why, or start it again
 *                 (multi_tenant_docker_hosts WP7); every handled action is on the dispatch list: restart,
 *                 clear, the journal, disk, file, schema and page reads, run installer and reclaim were
 *                 posted and ignored
 * @version 1.44 - the switch-over and the way back are confirmed in the system modal, not a checkbox
 * @version 1.43 - remove_site_certificate: the certificate a removed old container left on its host
 * @version 1.42 - decommission_node on the old machine of a switch-over says the new server was reached first
 * @version 1.41 - decommission_node on the old machine of a switch-over says the host proves the domain left
 *                 instead of asking for the site's approval (site_copy.md WP14)
 * @version 1.40 - a switch-over that is ready at once moves the proxied address in the same request: the
 *                 Cloudflare token is typed once
 * @version 1.39 - a copy from backups starts with no tick: nothing it does before the switch-over touches the site,
 *                 and the switch-over asks that the old server is off
 * @version 1.38 - the switch-over's method (proxied origin, IP swap, the owner's own DNS change) and a copy from
 *                backups (site_copy.md WP12, WP10)
 * @version 1.37 - site copy switch-over (specs/site_copy.md WP7a): copy_switch, copy_move, copy_retry_start,
 *                 copy_go_back, copy_finish; the DNS token is read from the form for that request only
 * @version 1.36 - Retry Install refuses an install the retired Clone made (mode from_backup), pointing at the Copy tab
 * @version 1.35 - case_note and case_read are gone: an incident's note and triage are set on its own page
 *                 (incident_triage.md WP1)
 * @version 1.34 - site copy (specs/site_copy.md WP8): copy_new_server, copy_own_server, copy_approve_join, copy_again,
 *                 copy_discard, superadmin-only, through SiteCopyRunner
 * @version 1.33 - save_api_credential reads the secret through FormWriterV2Base::process_secretinput()
 *                 (Reset and save blank removes it); clear_api_credential is gone
 * @version 1.32 - reset_failed_unit: the Clear button beside a failed unit
 * @version 1.31 - unit_journal and disk_usage: the Why? button beside a failed unit and the disk
 *                 button on the Host card post here; the unit is checked against the compiled list
 *                 in the builder, and disk_usage takes nothing at all
 * @version 1.30 - site_log and log_table_tail: the Logs forms on the overview post here; the picks are
 *                bounded by JobCommandBuilder's mirrored lists and the node refuses again on its own
 *                (specs/agent_log_access.md §4)
 * @version 1.29 - apply_update_all_on_host counts only nodes that host a site: the host's own node
 *                 shares the placement record and is neither an ungrouped site nor a sibling to
 *                 upgrade (docker-prod, 2026-09-15)
 * @version 1.28 - case_note and case_read: a human writes a note on one of the node's cases and marks it
 *                 read; neither closes it, because the node's own check is the truth about the fault
 * @version 1.27 - host_converge action: run fail2ban housekeeping on the machine now, through the
 *                host runner (operate primitive); the job's transcript is the record and a
 *                host_report follows it so the Host card shows the machine after the run.
 * @version 1.26 - host_report action: the node describes its machine (observe primitive), and the
 *                Host card on the overview renders it.
 * @version 1.25 - install_report action: the node reads its own first-boot install log
 *                (observe primitive), and the job page shows the verdicts and the tail.
 * @version 1.24 - publish_upgrade: build and sign a release on the node, as the node's own agent. A
 *                 plane that is another plane's node is published from here; a plane that manages
 *                 itself is published from its Publish page through the same builder
 *                 (specs/publish_as_node_action.md)
 * @version 1.23 - approve_join checks a join from a provisioned machine with the provider before binding:
 *                 the instance must be running at the join's address, and the node must be that
 *                 machine's site or host (specs/keyless_provisioning.md WP5)
 * @version 1.22 - review fixes: retry_install refuses a keyless bare-metal retry (one-shot) and a clone whose key
 *                 was released; the SSL button observes a certificate the machine already holds before asking
 * @version 1.21 - SSH is one bootstrap (specs/ssh_single_bootstrap.md): provision_ssl always starts the
 *                 agent chain (a container's certificate is issued on its host); enable_agent is gone
 * @version 1.20 - comment truth: apply_update_all_on_host queues primitives only; an unpaired
 *                 sibling throws and is logged, since the SSH fallback no longer exists
 * @version 1.20 - retry_install re-derives whether the bootstrap carries the site admin password from
 *                 the provision row, so a retry after the buyer revealed it still installs
 * @version 1.19 - the backup_database and backup_project actions are gone with their builders;
 *                 backup_run is the one backup a node detail page dispatches
 * @version 1.18 - the three restore actions dispatch through createFromBuild. Their builders now
 *                 have a primitive branch (kept shut by the destructive gate), and createJob
 *                 refuses an envelope — so the caller must be able to store either shape before
 *                 the gate can ever open, not on the morning it does
 * @version 1.17 - provision_ssl starts the agent SSL chain on a paired bare-metal node (same gates as
 *                 the scheduled pass) and dispatches through createFromBuild on the SSH path too
 * @version 1.16 - both apply_update actions dispatch through createFromBuild, so a paired node's
 *                 upgrade crosses the agent channel instead of being buried under a steps key
 * @version 1.15 - A1/A3 retirement: run_command (the console) and both copy_database actions are
 *                 gone. No plane composes an instruction for a node to run; copying a database is
 *                 backup-on-source then restore-on-target, human-present
 * @version 1.14 - enable_agent: switch a node's agent on remotely and, on request, have it ask to
 *                 join this plane. Approval is untouched — the fingerprint check is the security
 * @version 1.13 - unpair_agent converges on AgentChannelEndpoint::forgetAgent(), the same forgetting
 *                 the node-initiated leave endpoint performs
 * @version 1.12 - set_agent_channel removed: a connected agent is routed to unconditionally
 *                 (hard cutover, owner-set); approving the join is the routing decision
 * @version 1.11 - enrollment is a node-initiated join (Phase 1.5, A6): approve_join/reject_join
 *                 replace pair_agent; approval after a human fingerprint comparison IS the binding
 * @version 1.10 - agent channel actions: pair_agent (one-time token, shown once), unpair_agent,
 *                 and set_agent_channel (the per-node cutover flag)
 * @version 1.9 - a backup is refused for a node with no verified recovery key of its own, named as
 *                such on the tab; the management node's own key is no longer consulted, because no
 *                key is supplied to a node
 * @version 1.8 - save_backup_policy action (fleet default / custom schedule / off), and backup_run
 *                takes mode and full-interval from the node's policy so a manual run extends the
 *                same family of restore points the schedule builds
 * @version 1.7 - run_command action (node console): superadmin + per-node flag + step-up, and a
 *                refusal re-renders in place so the typed command survives
 * @version 1.6 - backup key escrow runs as a job step on the management node (the web user cannot read
 *                node SSH keys); the web request only checks that recovery is set up before letting
 *                an encrypting backup be created
 * @version 1.5 - purge_node refuses while offsite backups exist for the slug (or a target can't be
 *                listed) — deleting the record would orphan them; clear them from the target first
 * @version 1.4 - purge_node action: hard-delete a removed node's record (guarded — only after
 *                soft-delete; escrow + job history preserved via cascade rules)
 * @version 1.4 - delete_node's message says what else the removal did (ManagedNode::removal_notes())
 * @version 1.3 - decommission_node action: type-to-confirm guarded permanent site deletion
 *                (host teardown job); delete_node message clarifies it is record-only
 * @version 1.2 - reverse-DNS messages are plain text (display loop escapes); ensureNodeKey failures fail loud
 * @version 1.1
 */

require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAdminCsrf.php'));

class NodeDetailActions {

	/** Which tab a failed action redirects back to (its error message shows there). */
	private static $error_tab = [
		'check_status'             => 'overview',
		'refresh_status'           => 'overview',
		'use_reported_site_domain' => 'overview',
		'install_report'           => 'diagnostics',
		'host_report'              => 'overview',
		'host_converge'            => 'overview',
		'site_log'                 => 'diagnostics',
		'site_log_count'           => 'diagnostics',
		'log_table_tail'           => 'diagnostics',
		'unit_journal'             => 'overview',
		'site_converger'           => 'diagnostics',
		'largest_files'            => 'diagnostics',
		'disk_usage'               => 'diagnostics',
		'listening_sockets'        => 'diagnostics',
		'site_state_report'        => 'diagnostics',
		'install_security_updates' => 'overview',
		'refresh_site_containers'  => 'overview',
		'container_inventory'      => 'diagnostics',
		'mailbox_status'           => 'diagnostics',
		'mail_log_summary'         => 'diagnostics',
		'mail_test_send'           => 'diagnostics',
		'relay_status'             => 'diagnostics',
		'reboot_machine'           => 'overview',
		'auto_reboot'              => 'overview',
		'never_do_accept'          => 'overview',
		'never_do_clear'           => 'overview',
		'agent_left_accept'        => 'overview',
		'reset_failed_unit'        => 'overview',
		'restart_unit'             => 'overview',
		'move_to_plane'            => 'api_keys',
		'restart_container'        => 'overview',
		'hold_container'           => 'overview',
		'suspend_site'             => 'overview',
		'retry_hosted_mail'        => 'overview',
		'retry_hosted_ai'          => 'overview',
		'hosted_ai_add_credit'     => 'overview',
		'unsuspend_site'           => 'overview',
		'recreate_site'            => 'overview',
		'site_limits'              => 'overview',
		'data_root_migrate'        => 'overview',
		'data_root_enrol'          => 'overview',
		'data_root_unlock'         => 'overview',
		'data_root_escrow_retire'  => 'overview',
		'data_root_encrypt'        => 'overview',
		'data_root_decrypt'        => 'overview',
		'data_root_rekey'          => 'overview',
		'data_root_escrow_excuse'  => 'overview',
		'outbound_limits'          => 'overview',
		'run_installer'            => 'diagnostics',
		'file_head'                => 'diagnostics',
		'schema_probe'             => 'diagnostics',
		'reclaim_managed_file'     => 'diagnostics',
		'unban_address'            => 'diagnostics',
		'restore_release_file'     => 'overview',
		'repair_release_files'     => 'overview',
		'page_probe'               => 'diagnostics',
		'net_health'               => 'diagnostics',
		'web_workers'              => 'diagnostics',
		'vault_unlocker_counts'    => 'diagnostics',
		'package_signatures'       => 'diagnostics',
		'kernel_module'            => 'diagnostics',
		'top_processes'            => 'diagnostics',
		'php_sandbox_status'       => 'overview',
		'quiet_check'              => 'diagnostics',
		'site_validations'         => 'diagnostics',
		'edge_vs_origin'           => 'diagnostics',
		'restore_database'         => 'database',
		'restore_project'          => 'backups',
		'restore_chain'            => 'backups',
		'backup_run'               => 'backups',
		'save_backup_policy'       => 'backups',
		'move_backup_storage'      => 'backups',
		'apply_update'             => 'updates',
		'apply_update_all_on_host' => 'updates',
		'publish_upgrade'          => 'updates',
		'follow_plane_upgrade_source' => 'updates',
		'retry_install'            => 'overview',
		'provision_ssl'            => 'overview',
		'run_plugin_installers'    => 'overview',
		'update_database'          => 'overview',
		'restart_agent'            => 'api_keys',
		'set_reverse_dns'          => 'overview',
		'adopt_cloud_server'       => 'overview',
		'save_api_credential'      => 'api_keys',
		'approve_join'             => 'api_keys',
		'reject_join'              => 'api_keys',
		'unpair_agent'             => 'api_keys',
		'save_node'                => 'overview',
		'delete_node'              => 'overview',
		'decommission_node'        => 'overview',
		'bring_back_hosted'        => 'overview',
		'remove_site_certificate'  => 'overview',
		'purge_node'               => 'overview',
		'restore_node'             => 'overview',
		'copy_new_server'          => 'copy',
		'copy_own_server'          => 'copy',
		'copy_on_host'             => 'copy',
		'copy_approve_join'        => 'copy',
		'copy_again'               => 'copy',
		'copy_discard'             => 'copy',
		'copy_switch'              => 'copy',
		'copy_move'                => 'copy',
		'copy_retry_start'         => 'copy',
		'copy_retry_settle'        => 'copy',
		'copy_go_back'             => 'copy',
		'copy_finish'              => 'copy',
	];

	/**
	 * Handle the posted action, if any. Returns the redirect URL for a handled
	 * action; returns null when there is no action or it is unknown (the shell
	 * then renders the page).
	 */
	public static function dispatch($node, $session, string $base_url, string $page_regex): ?string {
		if (!($_POST && isset($_POST['action']))) {
			return null;
		}
		$action = (string) $_POST['action'];
		if (!isset(self::$error_tab[$action])) {
			return null; // unknown action — let the shell render the page normally
		}

		// CSRF once, before any handler runs (covers every action in $error_tab).
		if (!SmAdminCsrf::valid()) {
			self::fail($session, $page_regex, 'Invalid request token. Please try again.');
			return $base_url;
		}

		try {
			return self::run($action, $node, $session, $base_url, $page_regex);
		} catch (Throwable $e) {
			// R-3: any builder/save throw becomes a message + redirect, not a 500.
			self::fail($session, $page_regex, $e->getMessage());
			return $base_url . '&tab=' . self::$error_tab[$action];
		}
	}

	/**
	 * The per-action work. Each case returns the redirect URL. A validation
	 * bounce sets its own message and returns the tab URL; a builder/save throw
	 * is turned into a message + tab redirect by the central catch in dispatch().
	 *
	 * A handler may instead return null to re-render the current page with its
	 * message — for a refusal that would otherwise discard what the operator
	 * typed (the console's command box).
	 */
	private static function run($action, $node, $session, $base_url, $page_regex): ?string {
		$uid = $session->get_user_id();

		switch ($action) {

			case 'check_status': {
				$built = JobCommandBuilder::build_check_status($node);
				$job = ManagementJob::createFromBuild($node->key, 'check_status', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'use_reported_site_domain': {
				// The site moved and its agent says so: the record's address
				// follows, refused for what the status check's fill refuses.
				$domain = $node->reported_site_domain_mismatch();
				if ($domain === null) {
					self::fail($session, $page_regex, 'The site address already matches what the site reports, so nothing was changed.');
					return $base_url;
				}
				$refusal = ManagedNode::site_domain_refusal($node, $domain);
				if ($refusal !== null) {
					self::fail($session, $page_regex, 'The site address was not changed to https://' . $domain . ': ' . $refusal . '.');
					return $base_url;
				}
				$old = (string)$node->get('mgn_site_url');
				$node->set('mgn_site_url', 'https://' . $domain);
				$node->save();
				self::ok($session, $page_regex, 'The site address is now https://' . $domain . ' (it was ' . $old . ').');
				return $base_url;
			}

			case 'refresh_status': {
				// The site's figures (check_status) and the machine's account
				// (host_report): one ask from a person, whichever the node offers.
				// A job already queued or running for either is left to answer.
				$queued = 0;
				foreach (array('check_status' => 'build_check_status', 'host_report' => 'build_host_report') as $word => $builder) {
					if ($word === 'host_report' && !JobCommandBuilder::has_primitive($node, 'host_report')) { continue; }
					$open = ManagementJob::latestForNode($node->key, $word);
					if ($open && in_array($open->get('mjb_status'), array('pending', 'running'), true)) { $queued++; continue; }
					ManagementJob::createFromBuild($node->key, $word, JobCommandBuilder::$builder($node), null, $uid);
					$queued++;
				}
				$session->save_message(new DisplayMessage(
					'Refresh asked for. The node answers at its next check-in, usually within a minute; reload this page to see the new figures.',
					'Refresh asked for', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url . '&tab=overview';
			}

			case 'install_report': {
				$built = JobCommandBuilder::build_install_report($node);
				$job = ManagementJob::createFromBuild($node->key, 'install_report', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'host_report': {
				$built = JobCommandBuilder::build_host_report($node);
				$job = ManagementJob::createFromBuild($node->key, 'host_report', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'site_log': {
				$built = JobCommandBuilder::build_site_log($node,
					(string)($_POST['file'] ?? ''), !empty($_POST['previous']), (int)($_POST['lines'] ?? 100));
				$job = ManagementJob::createFromBuild($node->key, 'site_log', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'site_log_count': {
				$since_text = trim((string)($_POST['since'] ?? ''));
				$since = preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $since_text)
					? strtotime(str_replace('T', ' ', $since_text) . ' UTC') : false;
				if ($since === false) {
					throw new Exception('Give the start time as YYYY-MM-DD HH:MM, in UTC.');
				}
				$built = JobCommandBuilder::build_site_log_count($node, $since);
				$job = ManagementJob::createFromBuild($node->key, 'site_log_count', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'log_table_tail': {
				$built = JobCommandBuilder::build_log_table_tail($node,
					(string)($_POST['table'] ?? ''), (int)($_POST['rows'] ?? 50),
					isset($_POST['event']) && $_POST['event'] !== '' ? (string)$_POST['event'] : null,
					isset($_POST['hours']) && $_POST['hours'] !== '' ? (int)$_POST['hours'] : null,
					isset($_POST['kind']) && $_POST['kind'] !== '' ? (string)$_POST['kind'] : null,
					isset($_POST['older_than_hours']) && $_POST['older_than_hours'] !== '' ? (int)$_POST['older_than_hours'] : null);
				$job = ManagementJob::createFromBuild($node->key, 'log_table_tail', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'unit_journal': {
				// A window is whole numbers or nothing; text that is not one
				// is refused, not read as zero.
				$uj_whole = function ($key) {
					$v = trim((string)($_POST[$key] ?? ''));
					if ($v === '') { return null; }
					if (!preg_match('/^[0-9]{1,5}$/', $v)) { throw new Exception('That is not a whole number of minutes.'); }
					return (int)$v;
				};
				$uj_count = trim((string)($_POST['count'] ?? ''));
				$built = JobCommandBuilder::build_unit_journal($node,
					(string)($_POST['unit'] ?? ''), (int)($_POST['lines'] ?? 100),
					$uj_whole('ago_minutes'), $uj_whole('window_minutes'), $uj_count !== '' ? $uj_count : null);
				$job = ManagementJob::createFromBuild($node->key, 'unit_journal', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'site_converger': {
				$built = JobCommandBuilder::build_site_converger($node,
					(string)($_POST['site'] ?? ''), (int)($_POST['lines'] ?? 100));
				$job = ManagementJob::createFromBuild($node->key, 'site_converger', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'reset_failed_unit': {
				$built = JobCommandBuilder::build_reset_failed_unit($node, (string)($_POST['unit'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'reset_failed_unit', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'restart_unit': {
				$built = JobCommandBuilder::build_restart_unit($node, (string)($_POST['unit'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'restart_unit', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'move_to_plane': {
				// The machine asks the other management node to adopt it and
				// stays here until that is approved there (B31: a host agent
				// has no page of its own to move from).
				$built = JobCommandBuilder::build_move_to_plane($node, (string)($_POST['management_node'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'move_to_plane', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'restart_container': {
				$built = JobCommandBuilder::build_restart_container($node, (string)($_POST['name'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'restart_container', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'recreate_site': {
				// One site's container replaced now on a fresh image of the
				// host's current base, building first (multi_tenant_host_hardening D9).
				if (($sus = HostedSuspensions::open_for_container($node, (string)($_POST['name'] ?? ''))) !== null) {
					self::fail($session, $page_regex, 'This site is suspended (' . $sus->get('hsu_reason') . '); it is not replaced until it is unsuspended.');
					return $base_url . '&tab=overview';
				}
				$built = JobCommandBuilder::build_recreate_site($node, (string)($_POST['name'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'recreate_site', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'hold_container': {
				// A site on this host stopped and kept stopped, or started
				// again (multi_tenant_docker_hosts WP7). The reason stays on
				// the job here; the host is told only stop or start.
				$op = (string)($_POST['op'] ?? '');
				$record = null;
				if ($op === 'stop') {
					$reason = trim(preg_replace('/\s+/', ' ', (string)($_POST['reason'] ?? '')));
					if ($reason === '') {
						self::fail($session, $page_regex, 'Say why the site is held stopped; the reason is shown on its page until it is started again.');
						return $base_url . '&tab=overview';
					}
					$record = ['reason' => mb_substr($reason, 0, 200)];
				}
				if ($op === 'start' && ($sus = HostedSuspensions::open_for_container($node, (string)($_POST['name'] ?? ''))) !== null) {
					self::fail($session, $page_regex, 'This site is suspended (' . $sus->get('hsu_reason') . '). Start it with Unsuspend on '
						. 'its own node page, which also reopens its mail and puts back its backups.');
					return $base_url . '&tab=overview';
				}
				$built = JobCommandBuilder::build_hold_container($node, (string)($_POST['name'] ?? ''), $op);
				$job = ManagementJob::createFromBuild($node->key, 'hold_container', $built, $record, $uid);
				return self::jobUrl($job);
			}

			case 'retry_hosted_mail': {
				// A hosted site's email setup that stopped at failed
				// (CustomerCloudProvision::retry_mail).
				$provision = CustomerCloudProvision::latest_for_node($node->key);
				if ($provision === null) {
					self::fail($session, $page_regex, 'This node has no hosted site on record.');
					return $base_url . '&tab=overview';
				}
				try {
					$from = $provision->retry_mail();
				} catch (CustomerCloudProvisionException $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=overview';
				}
				self::ok($session, $page_regex, 'The email setup for ' . $provision->get('cvp_domain') . ' starts again (from '
					. str_replace('_', ' ', $from) . ') on the next provisioning pass.');
				return $base_url . '&tab=overview';
			}

			case 'retry_hosted_ai': {
				// AI credit setup that stopped at failed (specs/hosted_ai_credit.md §3.8):
				// back to pending, with a fresh push allowance.
				$account = HostedAiCredit::account_for_node($node);
				if ($account === null || (string)$account->get('hai_state') !== HostedAiAccount::STATE_FAILED) {
					self::fail($session, $page_regex, 'This site has no failed AI credit setup to retry.');
					return $base_url . '&tab=overview';
				}
				$account->set('hai_state', HostedAiAccount::STATE_PENDING);
				$account->set('hai_retry_time', gmdate('Y-m-d H:i:s'));
				$account->set('hai_attempts', 0);
				$account->set('hai_note', null);
				$account->save();
				self::ok($session, $page_regex, 'AI credit setup starts again on the next provisioning pass.');
				return $base_url . '&tab=overview';
			}

			case 'hosted_ai_add_credit': {
				// An operator's correction to a site's bought credit, with a
				// reason, on the ledger (class money).
				if (!Access::decide('money:write', $session)) {
					self::fail($session, $page_regex, 'Adding AI credit needs money permission.');
					return $base_url . '&tab=overview';
				}
				$account = HostedAiCredit::account_for_node($node);
				if ($account === null || in_array((string)$account->get('hai_state'),
						array(HostedAiAccount::STATE_REMOVED, HostedAiAccount::STATE_REMOVING), true)) {
					self::fail($session, $page_regex, 'This site has no AI credit account, or it is being closed.');
					return $base_url . '&tab=overview';
				}
				$raw = trim((string)($_POST['amount_usd'] ?? ''));
				if ($raw === '' || !is_numeric($raw) || (float)$raw == 0.0 || abs((float)$raw) > 1000) {
					self::fail($session, $page_regex, 'Enter an amount of AI spend in dollars, up to 1000 (negative to take credit off).');
					return $base_url . '&tab=overview';
				}
				try {
					HostedAiCredit::adjust($account, HostedAiCap::micro($raw), (string)($_POST['reason'] ?? ''), (int)$uid);
				} catch (Throwable $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=overview';
				}
				self::ok($session, $page_regex, HostedAiCap::dollars(HostedAiCap::micro($raw)) . ' of AI credit recorded for this site.');
				return $base_url . '&tab=overview';
			}

			case 'suspend_site':
			case 'unsuspend_site': {
				// A hosted site stopped for abuse, or started again; its
				// customer is emailed either way (HostedSuspensions).
				$provision = CustomerCloudProvision::latest_for_node($node->key);
				if ($provision === null) {
					self::fail($session, $page_regex, 'This node has no hosted site on record.');
					return $base_url . '&tab=overview';
				}
				if ($action === 'suspend_site') {
					$row = HostedSuspensions::suspend($provision, (string)($_POST['reason'] ?? ''), (int)$uid);
					self::ok($session, $page_regex, $provision->get('cvp_domain') . ' is suspended. ' . implode(' ', $row->steps()));
				} else {
					$row = HostedSuspensions::unsuspend($provision, (int)$uid);
					self::ok($session, $page_regex, $provision->get('cvp_domain') . ' is unsuspended.');
				}
				return $base_url . '&tab=overview';
			}

			case 'site_limits': {
				// A site on this host given new limits without a rebuild
				// (multi_tenant_docker_hosts WP6). An empty field keeps that limit.
				$built = JobCommandBuilder::build_site_limits($node, (string)($_POST['name'] ?? ''),
					(string)($_POST['memory'] ?? ''), (string)($_POST['cpus'] ?? ''), (string)($_POST['disk'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'site_limits', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'outbound_limits': {
				// The machine's outbound limits on or off, or their figures
				// set, the machine's or one container site's
				// (node_outbound_and_transfer WP5).
				$built = JobCommandBuilder::build_outbound_limits($node, [
					'action'     => (string)($_POST['op'] ?? ''),
					'ceiling'    => (string)($_POST['ceiling'] ?? ''),
					'conn_rate'  => (string)($_POST['conn_rate'] ?? ''),
					'conn_burst' => (string)($_POST['conn_burst'] ?? ''),
					'open_conns' => (string)($_POST['open_conns'] ?? ''),
					'site'       => (string)($_POST['site'] ?? ''),
				]);
				$job = ManagementJob::createFromBuild($node->key, 'outbound_limits', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'run_installer': {
				$built = JobCommandBuilder::build_run_installer($node, (string)($_POST['name'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'run_installer', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'file_head': {
				$built = JobCommandBuilder::build_file_head($node,
					(string)($_POST['file'] ?? ''), (int)($_POST['lines'] ?? 200), (string)($_POST['site'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'file_head', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'schema_probe': {
				$built = JobCommandBuilder::build_schema_probe($node, trim((string)($_POST['table'] ?? '')));
				$job = ManagementJob::createFromBuild($node->key, 'schema_probe', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'kernel_module': {
				$built = JobCommandBuilder::build_kernel_module($node, trim((string)($_POST['module'] ?? '')));
				$job = ManagementJob::createFromBuild($node->key, 'kernel_module', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'restore_release_file': {
				$built = JobCommandBuilder::build_restore_release_file($node, (string)($_POST['file'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'restore_release_file', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'repair_release_files': {
				$built = JobCommandBuilder::build_repair_release_files($node);
				$job = ManagementJob::createFromBuild($node->key, 'repair_release_files', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'unban_address': {
				$built = JobCommandBuilder::build_unban_address($node, (string)($_POST['jail'] ?? ''), (string)($_POST['address'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'unban_address', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'reclaim_managed_file': {
				$built = JobCommandBuilder::build_reclaim_managed_file($node, (string)($_POST['file'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'reclaim_managed_file', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'page_probe': {
				$built = JobCommandBuilder::build_page_probe($node,
					(string)($_POST['page'] ?? ''), (string)($_POST['viewer'] ?? 'anonymous'));
				$job = ManagementJob::createFromBuild($node->key, 'page_probe', $built, null, $uid);
				return self::jobUrl($job);
			}

			// Edge versus direct (specs/slow_request_diagnosis_words.md WP5): this
			// management node times the site itself, inside this request, and
			// files the completed job; no agent is involved.
			case 'edge_vs_origin': {
				$job = EdgeOriginProbe::run_and_record($node, $uid);
				return self::jobUrl($job);
			}

			case 'largest_files': {
				$built = JobCommandBuilder::build_largest_files($node);
				$job = ManagementJob::createFromBuild($node->key, 'largest_files', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'disk_usage': {
				$built = JobCommandBuilder::build_disk_usage($node);
				$job = ManagementJob::createFromBuild($node->key, 'disk_usage', $built, null, $uid);
				return self::jobUrl($job);
			}

			// The words of the running list (agent 1.76.0): three reads that take
			// nothing, and the reboot, which the builder refuses where the node
			// would (a container site, an encrypted data root that would wait
			// for its recovery key). And site_state_report (agent 1.86.0), a
			// fourth read that takes nothing, and install_security_updates
			// (agent 1.87.0), which takes nothing either: the machine's own
			// policy decides what it installs. refresh_site_containers (agent
			// 1.88.0) takes nothing: the host decides which sites are due.
			case 'listening_sockets':
			case 'container_inventory':
			case 'relay_status':
			case 'site_state_report':
			case 'install_security_updates':
			case 'refresh_site_containers':
			case 'net_health':
			case 'web_workers':
			case 'top_processes':
			case 'php_sandbox_status':
			case 'vault_unlocker_counts':
			case 'quiet_check':
			case 'reboot_machine': {
				$builder = 'build_' . $action;
				$built = JobCommandBuilder::$builder($node);
				$job = ManagementJob::createFromBuild($node->key, $action, $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'site_validations':
			case 'package_signatures': {
				// Asked at most once in ten minutes (ObserveWordAsk::ONCE_IN_MINUTES):
				// a second press shows the job already asked.
				$recent = ObserveWordAsk::recentJob($node, $action);
				if ($recent !== null) {
					return self::jobUrl($recent);
				}
				$builder = 'build_' . $action;
				$built = JobCommandBuilder::$builder($node);
				$job = ManagementJob::createFromBuild($node->key, $action, $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'mailbox_status': {
				// The site's mailbox: no domain for the spam-learning counts
				// and the domain list, or one of those domains for its Setup
				// rows, flags and DNS. The builder checks the shape; the node
				// refuses a domain it does not host.
				$domain = isset($_POST['domain']) ? (string)$_POST['domain'] : '';
				$built = JobCommandBuilder::build_mailbox_status($node, $domain);
				$job = ManagementJob::createFromBuild($node->key, 'mailbox_status', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'mail_log_summary': {
				// What the site's Postfix did with its mail: compiled counts,
				// behind the owner's log switch (the builder asks it).
				$built = JobCommandBuilder::build_mail_log_summary($node, (int)($_POST['hours'] ?? 24));
				$job = ManagementJob::createFromBuild($node->key, 'mail_log_summary', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'mail_test_send': {
				// One fixed test message from an ordinary hosted domain to the
				// probe mailbox; the node refuses a protected domain, test
				// mode and a second send within ten minutes.
				$built = JobCommandBuilder::build_mail_test_send($node, (string)($_POST['domain'] ?? ''));
				$job = ManagementJob::createFromBuild($node->key, 'mail_test_send', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'data_root_migrate': {
				// This host's data onto its data root (one_data_root WP4): its
				// services stop for one copy, and a move that does not finish
				// puts everything back.
				$built = JobCommandBuilder::build_data_root_migrate($node);
				$job = ManagementJob::createFromBuild($node->key, 'data_root_migrate', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'data_root_enrol': {
				// Its encrypted data root, enrolled with this management node
				// as holder (D3): the node signs, the secret is handed over in
				// answer, never written to the job.
				if ($node->is_self()) {
					self::fail($session, $page_regex, 'This is the management node\'s own machine: its key is held by another management node, never by itself (enrol it there).');
					return $base_url;
				}
				if (!DataRootEscrow::takes_new_enrolments()) {
					self::fail($session, $page_regex, DataRootEscrow::NO_NEW_ENROLMENTS);
					return $base_url;
				}
				$built = JobCommandBuilder::build_data_root_enrol($node);
				$job = ManagementJob::createFromBuild($node->key, 'data_root_enrol', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'data_root_unlock': {
				// The value the person's browser worked out from the machine's
				// sealed box (D2b); the recovery key itself never left it. The
				// machine takes it at its next ask, within ten seconds.
				$row = DataRootEscrow::for_node((int)$node->key);
				if (!$row) {
					self::fail($session, $page_regex, 'This management node holds nothing for this machine\'s data root.');
					return $base_url;
				}
				$row->accept_unlock_value((string)($_POST['shared'] ?? ''), (string)($_POST['public_key'] ?? ''));
				$session->save_message(new DisplayMessage(
					'Unlock sent. The machine takes it the next time it asks, within ten seconds, and starts its services; this page shows it open once its next report arrives.',
					'Unlock sent', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'data_root_encrypt': {
				// Encrypt it where it stands (D5): the recipient, then the
				// start; DataRootEncryptionOffer refuses, naming why, while any
				// precondition is unmet or encryption is not offered here.
				$job = DataRootEncryptionOffer::queue($node, !empty($_POST['keep_provider_layer']), $uid);
				return self::jobUrl($job);
			}

			case 'data_root_decrypt': {
				$built = JobCommandBuilder::build_data_root_decrypt($node);
				$job = ManagementJob::createFromBuild($node->key, 'data_root_decrypt', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'data_root_rekey': {
				// One machine at a time (D8): hours of disk work each, and a
				// fleet re-encrypting at once is a fleet slow at once.
				foreach (new MultiManagedNode(array('deleted' => false)) as $other) {
					$hr = json_decode((string)$other->get('mgn_last_host_report'), true);
					if ((int)$other->key !== (int)$node->key
							&& (($hr['data_root_encryption']['reencrypt'] ?? '') === 'reencrypt')) {
						self::fail($session, $page_regex, 'Not started: ' . $other->get('mgn_name')
							. ' is re-encrypting under a new key now. One machine at a time; start this one when it is done.');
						return $base_url;
					}
				}
				$built = JobCommandBuilder::build_data_root_rekey($node);
				$job = ManagementJob::createFromBuild($node->key, 'data_root_rekey', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'data_root_escrow_excuse': {
				// Tier 2 (D3): the owner says they caused what refused its boot
				// (a rescue boot they ran). Superadmin-only, and recorded with
				// their name: it trusts a root disk nothing else can vouch for.
				if (!Access::decide(10, $session)) {
					self::fail($session, $page_regex, 'Only a superadmin can say they caused it.');
					return $base_url;
				}
				$row = DataRootEscrow::for_node((int)$node->key);
				if (!$row || (string)$row->get('dre_tier2_event') === '') {
					self::fail($session, $page_regex, 'No boot of this machine is refused for its activity log.');
					return $base_url;
				}
				EscrowTier2::excuse($row, (int)$uid);
				$session->save_message(new DisplayMessage(
					'Recorded with your name. Its next ask is answered, if nothing new has happened to it since.',
					'Excused', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'auto_reboot': {
				// When the Reboot When Quiet task may reboot this machine
				// (RebootWhenQuietRunner): at the first quiet moment, only in the
				// nightly window, or never.
				$mode = (string)($_POST['mode'] ?? '');
				if (!in_array($mode, RebootWhenQuietRunner::MODES, true) || trim((string)$node->get('mgn_container_name')) !== '') {
					self::fail($session, $page_regex, 'That is not a setting for this machine.');
					return $base_url;
				}
				$node->set('mgn_auto_reboot', $mode);
				$node->save();
				$said = array('quiet' => 'It reboots by itself at the first moment nobody is busy on it, or in the nightly window once it has owed a reboot a day.',
					'window' => 'It reboots by itself only in the nightly window (04:00-05:00 UTC), when it owes a reboot.',
					'never' => 'It never reboots by itself; Fleet Security lists it while it owes a reboot.');
				$session->save_message(new DisplayMessage($said[$mode], 'Automatic reboot', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'never_do_accept': {
				// A person says everything the never-do alarm holds is theirs
				// (NeverDoCheck). Each item is remembered by path and content;
				// recorded with their name, and what was accepted goes to the
				// error log so it outlives the state.
				$nd = NeverDoCheck::state($node);
				if (!$nd || empty($nd['alarm'])) {
					self::fail($session, $page_regex, 'The security sentinel\'s alarm holds nothing on this machine.');
					return $base_url;
				}
				foreach ($nd['alarm'] as $u) {
					error_log('[NeverDoCheck] node ' . (int)$node->key . ' marked safe by user ' . (int)$uid . ': ' . NeverDoCheck::describe($u));
				}
				$node->set('mgn_never_do', json_encode(NeverDoCheck::accept($nd, (int)$uid, time())));
				$node->save();
				$session->save_message(new DisplayMessage(
					'Marked safe, with your name. Each of these stays quiet until its content changes; the incident clears on the next pass.',
					'Marked safe', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'agent_left_accept': {
				// A person says the agent's goodbye, which nothing here asked
				// for, was theirs (plane:agent_left_unasked). Recorded with
				// their name in the incident's history and the error log. The
				// button is on the incident page only; posted before the first
				// reconcile pass has opened one, the error log is the record.
				if (!$node->agent_left_unasked()) {
					self::fail($session, $page_regex, 'This machine has no goodbye waiting for anyone to answer for.');
					return $base_url;
				}
				$left = $node->agent_moved_away();
				$who = new User((int)$uid, TRUE);
				$who = trim((string)$who->display_name()) . ' (user ' . (int)$uid . ')';
				error_log('[AGENT_LEFT_ACCEPTED] ' . $who . ' said the goodbye of node ' . (int)$node->key . ' on ' . $left['time'] . ' UTC was '
					. (JoinedServers::is_owner_added($node) ? 'its owner\'s' : 'theirs'));
				// The record is the incident's own history, which no node setting rewrites.
				$open = IncidentRecord::open_for((int)$node->key, IncidentSourceAgentLeftUnasked::NAME);
				if ($open) {
					// On a server its owner added, the answer on the page is that its owner disconnected it.
					IncidentTriage::note($open, $who . (JoinedServers::is_owner_added($node)
						? ' said its owner disconnected this server.' : ' said this goodbye was their doing.'), (int)$uid);
				}
				$node->set('mgn_agent_left_unasked', false);
				$node->save();
				$session->save_message(new DisplayMessage(
					'Recorded, with your name. The incident clears on the next pass.',
					'Recorded', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'never_do_clear': {
				// The never-do review list looked at (NeverDoCheck): what the
				// machine last showed becomes what is expected. It raises
				// nothing, but what was cleared goes to the error log too.
				$nd = NeverDoCheck::state($node);
				if (!$nd || empty($nd['review'])) {
					self::fail($session, $page_regex, 'There is nothing to review on this machine.');
					return $base_url;
				}
				foreach ($nd['review'] as $u) {
					error_log('[NeverDoCheck] node ' . (int)$node->key . ' review cleared by user ' . (int)$uid . ': ' . NeverDoCheck::describe($u));
				}
				$node->set('mgn_never_do', json_encode(NeverDoCheck::clear($nd, (int)$uid, time())));
				$node->save();
				$session->save_message(new DisplayMessage(
					'Cleared, with your name. The machine\'s lists as it last reported them are what is expected now.',
					'Cleared', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'data_root_escrow_retire': {
				$row = DataRootEscrow::for_node((int)$node->key);
				if (!$row) {
					self::fail($session, $page_regex, 'This management node holds nothing for this machine\'s data root.');
					return $base_url;
				}
				$row->retire();
				$session->save_message(new DisplayMessage(
					'This management node no longer holds that machine\'s key. It opens by its recovery key until it is enrolled again.',
					'Enrolment removed', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				return $base_url;
			}

			case 'host_converge': {
				$built = JobCommandBuilder::build_host_converge($node);
				$job = ManagementJob::createFromBuild($node->key, 'host_converge', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'backup_run': {
				// This management node's own backup of the node, run now instead of
				// waiting for its schedule. Same engine, same chain, same shelf
				// and same retention as the scheduled one — an on-demand backup
				// that landed somewhere else would be a restore point nobody's
				// retention was counting. Mode and full-interval come from the
				// node's policy for the same reason: a full-mode node handed a
				// chain run (or vice versa) would file under the other family
				// and skew what retention keeps.
				if (!$node->get('mgn_web_root')) {
					self::fail($session, $page_regex,
						'This node does not host a Joinery site, so there is nothing to back up.');
					return $base_url . '&tab=backups';
				}
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupPolicy.php'));
				$policy = FleetBackupPolicy::for_node($node);
				$params = [
					'type'               => (($_POST['backup_scope'] ?? 'project') === 'database') ? 'database' : 'project',
					'mode'               => $policy['mode'],
					'full_interval_days' => $policy['full_interval_days'],
				];
				try {
					$built = JobCommandBuilder::build_backup_run($node, $params);
				} catch (Exception $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=backups';
				}
				// A paired node gets a primitive envelope here, not steps.
				$job = ManagementJob::createFromBuild($node->key, 'backup_run', $built, $params, $uid);
				return self::jobUrl($job);
			}

			case 'save_backup_policy': {
				// Three positions, stored three ways. "Fleet default" stores
				// nothing, so the node follows future changes to the fleet
				// settings; "off" stores exactly that decision; "custom" stores
				// the full field set, frozen against the fleet default — a value
				// the operator saw and saved is a value they chose.
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupPolicy.php'));
				$source = (string)($_POST['backup_policy_source'] ?? 'default');
				if ($source === 'off') {
					$node->set('mgn_backup_policy', ['enabled' => false]);
				} elseif ($source === 'custom') {
					$node->set('mgn_backup_policy', FleetBackupPolicy::from_form($_POST));
				} else {
					$node->set('mgn_backup_policy', null);
				}
				$node->save();
				$session->save_message(new DisplayMessage(
					'Backup schedule saved.', 'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=backups';
			}

			case 'move_backup_storage': {
				// New backups go to the chosen target; the backups already taken
				// stay where they are, readable and restorable, and age out
				// there once the new target holds a verified one
				// (specs/storage_targets.md R3). Nothing is copied.
				$to = new BackupTarget((int)($_POST['bkt_backup_target_id'] ?? 0), TRUE);
				$before = JobCommandBuilder::get_target($node);
				StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node->key, $to);
				self::ok($session, $page_regex, 'New backups of this node now go to "' . $to->get('bkt_name') . '". '
					. ($before && (int)$before->key !== (int)$to->key
						? 'Its backups on "' . $before->get('bkt_name') . '" stay there, readable and restorable, and age out '
							. 'once the new target holds a verified backup.'
						: 'Its next backup starts a full backup there.'));
				return $base_url . '&tab=backups';
			}

			case 'restore_database': {
				$filename   = trim($_POST['backup_filename'] ?? '');
				$local_path = trim($_POST['backup_local_path'] ?? '');
				$cloud_path = trim($_POST['backup_cloud_path'] ?? '');
				if ($filename && ($local_path || $cloud_path)) {
					$params = [
						'filename'   => $filename,
						'local_path' => $local_path ?: null,
						'cloud_path' => $cloud_path ?: null,
					];
					// createFromBuild, not createJob: build_restore_database() has a
					// primitive branch, and createJob refuses an envelope outright.
					// The branch cannot fire in this build — restore is destructive
					// and node_can_dispatch_destructive() is false — but the call
					// site is where the last such change broke the nightly fleet
					// backup at 04:00, so it stops being a thing anyone has to
					// remember on the day the gate opens.
					$built = JobCommandBuilder::build_restore_database($node, $params);
					$job = ManagementJob::createFromBuild($node->key, 'restore_database', $built, $params, $uid);
					return self::jobUrl($job);
				}
				return $base_url . '&tab=database';
			}

			case 'restore_project': {
				$filename   = trim($_POST['backup_filename'] ?? '');
				$local_path = trim($_POST['backup_local_path'] ?? '');
				$cloud_path = trim($_POST['backup_cloud_path'] ?? '');
				if (!$filename || (!$local_path && !$cloud_path)) {
					return $base_url . '&tab=backups';
				}
				$params = [
					'filename'      => $filename,
					'local_path'    => $local_path ?: null,
					'cloud_path'    => $cloud_path ?: null,
					'domain'        => trim($_POST['restore_domain'] ?? ''),
					'skip_database' => empty($_POST['restore_database']),
					'skip_files'    => empty($_POST['restore_files']),
				];
				// A missing or malformed domain throws out of the builder; the
				// central catch in dispatch() turns that into a message on the
				// Backups tab rather than a 500.
				$built = JobCommandBuilder::build_restore_project($node, $params);
				$job = ManagementJob::createFromBuild($node->key, 'restore_project', $built, $params, $uid);
				return self::jobUrl($job);
			}

			case 'restore_chain': {
				$params = [
					'chain_id'      => trim($_POST['chain_id'] ?? ''),
					'profile'       => trim($_POST['chain_profile'] ?? ''),
					'seq'           => trim($_POST['chain_seq'] ?? ''),
					'domain'        => trim($_POST['restore_domain'] ?? ''),
					'skip_database' => empty($_POST['restore_database']),
				];
				// Only a run a Prepare has put on the node: the node refuses any
				// other, after the job was queued and approved for nothing.
				$prepared = BackupChainListHelper::staged_runs($node)[$params['chain_id']] ?? array();
				if ($params['seq'] === '' || !in_array((int)$params['seq'], $prepared, true)) {
					self::fail($session, $page_regex, 'That backup is not prepared on the node. Press Prepare on its row first: '
						. 'it downloads what restoring that run needs onto the node, and Restore is offered once it is done.');
					return $base_url . '&tab=backups';
				}
				$built = JobCommandBuilder::build_restore_chain($node, $params);
				$job = ManagementJob::createFromBuild($node->key, 'restore_chain', $built, $params, $uid);
				return self::jobUrl($job);
			}

			case 'apply_update': {
				// createFromBuild, not createJob: build_apply_update now returns
				// a primitive envelope on a paired node, and createJob would
				// bury it under a "steps" key where isPrimitiveJob() cannot see
				// it. The job would then be handed to the step executor and the
				// agent would fail to parse it. That is not hypothetical — it is
				// exactly what happened to the nightly fleet backup the morning
				// build_backup_run grew its primitive branch.
				$built = JobCommandBuilder::build_apply_update($node);
				$job = ManagementJob::createFromBuild($node->key, 'apply_update', $built, [], $uid);
				return self::jobUrl($job);
			}

			case 'publish_upgrade': {
				// The node builds and signs its own release, as its own agent.
				// Apply and publish applies the version the page offered first,
				// and publishes once that apply has proved good.
				$notes = trim((string)($_POST['release_notes'] ?? ''));
				$stages = StagedRolloutRunner::posted_nodes($_POST, StagedRolloutRunner::deploy_all_plan());
				// A submit button posts its name with an empty value.
				if (isset($_POST['btn_apply_and_publish'])) {
					$job = ApplyAndPublish::request($node, $notes, trim((string)($_POST['apply_target'] ?? '')),
						$stages, $uid);
					return self::jobUrl($job);
				}
				$job = ApplyAndPublish::queuePublish($node, [
					'release_notes' => $notes,
					'major'         => $_POST['version_major'] ?? null,
					'minor'         => $_POST['version_minor'] ?? null,
					'patch'         => $_POST['version_patch'] ?? null,
				], $stages, $uid);
				return self::jobUrl($job);
			}

			case 'apply_update_all_on_host': {
				// Siblings share a placement record (mgn_mgh_managed_host_id), never a host
				// string. A node with no placement record has no known siblings, so
				// the action covers just it. Either way, a LIVE node at the same
				// address that the placement grouping would miss is a refusal, not
				// a silent skip — "all sites on this host" must never quietly mean
				// "some".
				//
				// "Sites" throughout. The host's own node — the machine's agent,
				// in machine posture — carries the same address and may share
				// the placement record, and it is neither an ungrouped site
				// nor a sibling with a release to apply (ManagedNode::hosts_site).
				$host_id = (int)$node->get('mgn_mgh_managed_host_id');
				$ungrouped = [];
				$at_address = new MultiManagedNode(
					['host' => (string)$node->get('mgn_host'), 'enabled' => true, 'deleted' => false],
					['mgn_slug' => 'ASC']
				);
				foreach ($at_address as $other) {
					if ((int)$other->key === (int)$node->key || !$other->hosts_site()) continue;
					if ((int)$other->get('mgn_mgh_managed_host_id') !== $host_id) {
						$ungrouped[] = $other->get('mgn_slug');
					}
				}
				$ungrouped = implode(', ', $ungrouped);
				if ($ungrouped !== '') {
					self::fail($session, $page_regex,
						"Some sites at this address are not grouped under this host record ({$ungrouped}). "
						. 'Assign them on their node pages first, so this action covers every site.');
					return $base_url . '&tab=updates';
				}
				if ($host_id) {
					$siblings = new MultiManagedNode(
						['host_id' => $host_id, 'enabled' => true, 'deleted' => false],
						['mgn_slug' => 'ASC']
					);
					$siblings->load();
				} else {
					$siblings = new MultiManagedNode(['deleted' => false]);
					$siblings->add($node);
				}
				if ($siblings->count() === 0) {
					self::fail($session, $page_regex, 'No eligible sites found on this host.');
					return $base_url . '&tab=updates';
				}
				$queued = 0;
				foreach ($siblings as $sibling) {
					// Not a site: nothing to upgrade, nothing to report.
					if (!$sibling->hosts_site()) continue;
					try {
						// Same entry point as the single-node case above; an
						// unpaired sibling throws and is logged rather than
						// silently skipped.
						$built = JobCommandBuilder::build_apply_update($sibling);
						ManagementJob::createFromBuild($sibling->key, 'apply_update', $built, [], $uid);
						$queued++;
					} catch (Exception $e) {
						error_log("apply_update_all_on_host: failed to queue node {$sibling->key}: " . $e->getMessage());
					}
				}
				if ($queued === 0) {
					self::fail($session, $page_regex, 'No jobs were queued.');
					return $base_url . '&tab=updates';
				}
				$session->save_message(new DisplayMessage(
					"Queued {$queued} upgrade " . ($queued === 1 ? 'job' : 'jobs') . " for sites on this host.",
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return '/admin/server_manager?tab=jobs';
			}

			case 'retry_install': {
				// A Starter site in a container is installed by its host's agent
				// (site_create), not from a first boot of its own: its retry puts the paid row
				// back to ready, and the next provisioning pass installs it on the
				// same node with the same sealed password.
				$starter_row = CustomerCloudProvision::latest_for_node((int)$node->key);
				if ($starter_row && $starter_row->is_container()) {
					require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionStarterSites.php'));
					try {
						ProvisionStarterSites::retry($starter_row);
					} catch (Exception $e) {
						self::fail($session, $page_regex, $e->getMessage());
						return $base_url;
					}
					self::ok($session, $page_regex, 'The site\'s install will run again on its host at the next provisioning pass.');
					return $base_url;
				}
				// A server this management node made is installed again from a
				// new first boot: re-imaged, or made anew where the provider
				// cannot re-image with one (ProvisionCustomerCloud::retry_install).
				try {
					$said = ProvisionCustomerCloud::retry_install(CustomerCloudProvision::latest_for_node((int)$node->key), (int)$uid);
				} catch (Exception $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url;
				}
				self::ok($session, $page_regex, $said);
				return $base_url;
			}

			case 'provision_ssl': {
				$domain = parse_url($node->get('mgn_site_url'), PHP_URL_HOST);
				if (!$domain) {
					self::fail($session, $page_regex, 'Cannot provision SSL: node has no site URL with a domain.');
					return $base_url . '&tab=overview';
				}
				// Look first: the machine may already hold the certificate (the
				// host's own timer issued it), in which case the button is the
				// same observation the scheduled pass makes, and no job.
				if (ProvisionPendingSsl::certificate_observed($node, $domain)) {
					$node->set('mgn_ssl_state', 'active');
					$node->save();
					$session->save_message(new DisplayMessage(
						'A certificate for ' . $domain . ' is already on the machine; the node is marked active.',
						'Success', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
					return $base_url . '&tab=overview';
				}
				// A certificate is issued by the node's own agent (bare metal) or
				// its host's (a container), by a chain of jobs rather than one.
				// This dispatches the first step through the same entry the
				// scheduled pass uses — so the button and the timer are the same
				// operation, with the same Cloudflare, core-version and A-record
				// gates — and the pass carries it the rest of the way.
				$outcome = ProvisionPendingSsl::begin_chain($node, $domain, $uid);
				if ($outcome['error'] !== '') {
					self::fail($session, $page_regex, 'Cannot provision SSL: ' . $outcome['error']);
					return $base_url . '&tab=overview';
				}
				// Marked pending either way: the node IS awaiting a certificate,
				// and that is what makes the scheduled pass pick it up once the
				// wait the note describes is over.
				$node->set('mgn_ssl_state', 'pending');
				$node->save();
				if ($outcome['started'] === 0) {
					self::fail($session, $page_regex, $outcome['note'] !== ''
						? $outcome['note']
						: 'SSL provisioning is queued; nothing could be dispatched yet.');
					return $base_url . '&tab=overview';
				}
				return $base_url . '&tab=jobs';
			}

			case 'run_plugin_installers': {
				$built = JobCommandBuilder::build_run_plugin_installers($node);
				$job = ManagementJob::createFromBuild($node->key, 'run_plugin_installers', $built, [], $uid);
				return self::jobUrl($job);
			}

			case 'update_database': {
				try {
					$built = JobCommandBuilder::build_update_database($node);
				} catch (Exception $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=overview';
				}
				$job = ManagementJob::createFromBuild($node->key, 'update_database', $built, [], $uid);
				return self::jobUrl($job);
			}

			case 'follow_plane_upgrade_source': {
				try {
					$built = JobCommandBuilder::build_follow_plane_upgrade_source($node);
				} catch (Exception $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=updates';
				}
				$job = ManagementJob::createFromBuild($node->key, 'follow_plane_upgrade_source', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'restart_agent': {
				// Primitive-only, so this can throw for an unpaired node — the
				// message says why, and there is deliberately no SSH fallback
				// to quietly succeed with (that fallback would be pkill).
				try {
					$built = JobCommandBuilder::build_restart_agent($node);
				} catch (Exception $e) {
					self::fail($session, $page_regex, $e->getMessage());
					return $base_url . '&tab=api_keys';
				}
				$job = ManagementJob::createFromBuild($node->key, 'restart_agent', $built, null, $uid);
				return self::jobUrl($job);
			}

			case 'set_reverse_dns': {
				if ($node->agent_moved_away() !== null) {
					throw new Exception($node->agent_moved_away_text() . ' Its reverse DNS is set from where it is managed now.');
				}
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeReverseDns.php'));
				$rdns_hostname = trim($_POST['rdns_hostname'] ?? '');
				$rdns_addresses = (string)($_POST['rdns_addresses'] ?? NodeReverseDns::ADDRESSES_BOTH);
				try {
					$result = NodeReverseDns::set($node, $rdns_hostname, null, null, $rdns_addresses);
					// Messages are plain text: the display loop escapes them, so
					// pre-escaping double-encodes and embedded HTML renders literally.
					$session->save_message(new DisplayMessage(
						'Reverse DNS set: ' . NodeReverseDns::summary($result) . '. Resolver caches may take a few minutes to catch up.',
						'Saved', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
					));
				} catch (NodeReverseDnsException $e) {
					$msg = $e->getMessage();
					if ($e->reconnect) {
						$msg .= ' Re-connect the cloud account at /profile/server_manager/connect_cloud, then retry.';
					}
					$session->save_message(new DisplayMessage(
						$msg, 'Error', $page_regex, DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
					));
				}
				return $base_url . '&tab=overview';
			}

			case 'adopt_cloud_server': {
				try {
					$provision = CloudServerAdoption::adopt($node, (int)$uid, trim((string)($_POST['expect_instance'] ?? '')));
					self::ok($session, $page_regex, 'Adopted the server ' . $provision->get('cvp_instance_id')
						. ' (' . $provision->get('cvp_instance_ip') . ', ' . $provision->get('cvp_region') . ') as provision #'
						. (int)$provision->key . '. Reverse DNS and an IP-swap switch-over can reach it from here.');
				} catch (CloudServerAdoptionException $e) {
					self::fail($session, $page_regex, 'Not adopted. ' . $e->getMessage());
				}
				return $base_url . '&tab=overview';
			}

			case 'save_api_credential': {
				$pub = trim($_POST['mgn_api_public_key'] ?? '');
				$tls_insecure = !empty($_POST['mgn_tls_insecure']);
				$node->set('mgn_api_public_key', $pub !== '' ? $pub : null);
				// A stored secret is a locked field: not posted, it is kept; after
				// Reset, blank removes it and text replaces it. A secret without
				// its public half is useless, so clearing the public key removes
				// the secret with it.
				list($sec_what, $sec) = FormWriterV2Base::process_secretinput(
					$_POST, 'mgn_api_secret_key', $node->api_secret_key() !== null);
				if ($sec_what === FormWriterV2Base::SECRET_SET) {
					$node->set_api_secret_key($sec);
				} elseif ($sec_what === FormWriterV2Base::SECRET_CLEAR || $pub === '') {
					$node->set_api_secret_key(null);
				}
				$node->set('mgn_tls_insecure', $tls_insecure);
				$node->save();
				$node->load();
				$session->save_message(new DisplayMessage(
					($node->get('mgn_api_public_key') && $node->api_secret_key() !== null)
						? 'API credential saved.' : 'API credential saved. Without both keys, this node\'s API is not read.',
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=api_keys';
			}

			// ── Site copy (specs/site_copy.md WP8) ──
			// Superadmin-only, every one: a copy carries every secret the site
			// has to another machine (its owner still approves each export on
			// the site itself).

			case 'copy_new_server':
			case 'copy_own_server':
			case 'copy_on_host':
			case 'copy_approve_join':
			case 'copy_again':
			case 'copy_discard':
			case 'copy_switch':
			case 'copy_move':
			case 'copy_retry_start':
			case 'copy_retry_settle':
			case 'copy_go_back':
			case 'copy_finish': {
				if (!Access::decide(10, $session)) {
					self::fail($session, $page_regex, 'Copying a site is superadmin-only.');
					return $base_url . '&tab=copy';
				}
				$copy_url = $base_url . '&tab=copy';
				// Where the copy comes from: the running site, or its backups
				// alone (WP10).
				$copy_from = (string)($_POST['copy_from'] ?? SiteCopy::FROM_SOURCE);
				if ($action === 'copy_new_server') {
					// The region and size fields are the chosen account's provider's.
					$copy_account = (string)($_POST['copy_account'] ?? '');
					$copy_provider = preg_replace('/[^a-z0-9]/', '', HeldCloudAccounts::provider_of_key($copy_account));
					SiteCopyRunner::start_new_server($node, [
						'account' => $copy_account,
						'region'  => (string)($_POST['copy_region_' . $copy_provider] ?? ''),
						'type'    => (string)($_POST['copy_type_' . $copy_provider] ?? ''),
						'carry_root_keys'  => !empty($_POST['copy_carry_root_keys']),
						'key_fingerprints' => (string)($_POST['copy_key_fingerprints'] ?? ''),
					], $uid, $copy_from);
					self::ok($session, $page_regex, 'The new server is being created. Its install takes a few minutes; '
						. 'the copy starts once its agent has joined.');
					return $copy_url;
				}
				if ($action === 'copy_own_server') {
					SiteCopyRunner::start_own_server($node, $uid, $copy_from);
					return $copy_url;
				}
				if ($action === 'copy_on_host') {
					SiteCopyRunner::start_on_host($node, (int)($_POST['copy_host'] ?? 0), $uid, $copy_from);
					self::ok($session, $page_regex, 'The host is installing the copy. It builds the copy\'s image, which takes a few '
						. 'minutes; the copy starts once its agent has joined.');
					return $copy_url;
				}
				$site_copy = SiteCopy::live_for_source((int)$node->key);
				if (!$site_copy) {
					self::fail($session, $page_regex, 'This site has no copy.');
					return $copy_url;
				}
				if ($action === 'copy_approve_join') {
					$request = self::load_join_request((int)($_POST['ajr_agent_join_request_id'] ?? 0), $session, $page_regex);
					if (!$request) {
						return $copy_url;
					}
					$copy_node = SiteCopyRunner::approve_join($site_copy, $request);
					self::ok($session, $page_regex, 'The copy\'s agent is connected (key '
						. AgentJoinRequest::display_fingerprint((string)$request->get('ajr_fingerprint')) . ') as '
						. $copy_node->get('mgn_name') . '. The first copy run starts when it reports what it can do.');
					return $copy_url;
				}
				if ($action === 'copy_again') {
					SiteCopyRunner::copy_again($site_copy, $uid);
					return $copy_url;
				}
				// The switch-over (specs/site_copy.md WP7a, WP12, WP10). The DNS
				// token is typed at the first press and held, sealed, until
				// the switch-over is kept or gone back from (SiteCopy
				// hold_dns_credential); a press with none held asks for it.
				if ($action === 'copy_switch') {
					if (empty($_POST['copy_confirm'])) {
						self::fail($session, $page_regex, 'The switch-over was not confirmed; nothing was done.');
						return $copy_url;
					}
					$method = (string)($_POST['copy_method'] ?? '');
					$driver = self::takes_dns_token($method) ? self::copy_dns_driver($node, true, $method) : null;
					SiteCopyRunner::begin_switch($site_copy, $method, $driver, $uid);
					self::hold_typed_dns($site_copy);
					// A copy ready at once (from backups, nothing to power off)
					// moves its address in this same request, with the token
					// already typed: nothing waits between the check and the move.
					$site_copy->load();
					if ($driver !== null && $method === SiteCopyRunner::METHOD_PROXIED && $site_copy->status() === SiteCopy::STATUS_READY) {
						SiteCopyRunner::move_address($site_copy, $driver, $uid);
						self::ok($session, $page_regex, 'The records name the copy. It takes over as the site once the proxy reaches it; this page follows it.');
						return $copy_url;
					}
					self::ok($session, $page_regex, $site_copy->from_backups()
						? 'The switch-over has begun. Move the address once the copy is ready.'
						: 'The site is frozen: visitors see the maintenance page while the final copy runs. Move the address once it matches.');
					return $copy_url;
				}
				if ($action === 'copy_move') {
					$method = (string)($site_copy->switch_record()['method'] ?? SiteCopyRunner::METHOD_PROXIED);
					SiteCopyRunner::move_address($site_copy,
						self::takes_dns_token($method) ? self::copy_dns_driver($node, true, $method, $site_copy) : null, $uid,
						function () use ($site_copy) { self::hold_typed_dns($site_copy); });
					self::hold_typed_dns($site_copy);
					if (SiteCopyRunner::starts_first($site_copy)) {
						self::ok($session, $page_regex, 'The copy is taking over as the site, and the old server passes visitors on to it. '
							. ($method === SiteCopyRunner::METHOD_DNS ? 'The site\'s records change once the copy holds its certificate; this page follows it.'
								: 'Once it has started, this page says which records to change at your DNS host.'));
						return $copy_url;
					}
					self::ok($session, $page_regex, $method === SiteCopyRunner::METHOD_PROXIED
						? 'The records name the copy. It takes over as the site once the proxy reaches it; this page follows it.'
						: ($method === SiteCopyRunner::METHOD_DNS || $method === SiteCopyRunner::METHOD_MANUAL
							? 'The records name the copy, which is taking over as the site. Visitors whose resolvers still name the old server '
								. 'are forwarded to it until the move settles; this page follows it.'
							: 'The address is moving. This page follows it.'));
					return $copy_url;
				}
				if ($action === 'copy_retry_start') {
					// Records still to change take the token, held or typed now.
					$method = (string)($site_copy->switch_record()['method'] ?? '');
					SiteCopyRunner::retry_start($site_copy, $method === SiteCopyRunner::METHOD_DNS
						? self::copy_dns_driver($node, SiteCopyRunner::address_waits($site_copy), $method, $site_copy) : null,
						function () use ($site_copy) { self::hold_typed_dns($site_copy); });
					return $copy_url;
				}
				if ($action === 'copy_retry_settle') {
					SiteCopyRunner::retry_settle($site_copy);
					return $copy_url;
				}
				if ($action === 'copy_go_back') {
					$copy_row = SiteCopyRunner::copy_row($site_copy, true);
					if ($copy_row && trim((string)$copy_row->get('mgn_install_state')) === 'retired' && empty($_POST['copy_confirm'])) {
						self::fail($session, $page_regex, 'Going back was not confirmed: it loses what was written on the new '
							. 'server since it started. Nothing was done.');
						return $copy_url;
					}
					$method = (string)($site_copy->switch_record()['method'] ?? SiteCopyRunner::METHOD_PROXIED);
					SiteCopyRunner::go_back($site_copy, self::takes_dns_token($method) ? self::copy_dns_driver($node, false, $method, $site_copy) : null);
					// Going back has put the records back: the token's work is done.
					$site_copy->load();
					$site_copy->drop_dns_credential();
					self::ok($session, $page_regex, 'Going back: the site starts again on its own server.');
					return $copy_url;
				}
				if ($action === 'copy_finish') {
					$method = (string)($site_copy->switch_record()['method'] ?? '');
					$server = SiteCopyRunner::finish($site_copy,
						$method === SiteCopyRunner::METHOD_DNS ? self::copy_dns_driver($node, true, $method, $site_copy) : null);
					$site_copy->load();
					$site_copy->drop_dns_credential();
					self::ok($session, $page_regex, 'The switch-over is kept, and the way back is closed.' . ($server !== ''
						? ' Delete the old server at its provider: ' . $server . '.' : ''));
					return $copy_url;
				}
				$server = SiteCopyRunner::server_to_delete($site_copy);
				SiteCopyRunner::discard($site_copy);
				self::ok($session, $page_regex, 'The copy is discarded.' . ($server !== ''
					? ' Delete its server at the provider: ' . $server . '.' : ''));
				return $copy_url;
			}

			// ── The agent channel (specs/agent_on_node_architecture.md §3.1) ──

			case 'approve_join': {
				// Approval IS enrollment (Phase 1.5, A6): no secret was ever
				// shared, so the human comparing the fingerprint against the
				// node's own panel is the entire trust decision. Superadmin-only,
				// and the binding is stamped visibly below so an approval nobody
				// expected is seen rather than silent.
				if (!Access::decide(10, $session)) {
					self::fail($session, $page_regex, 'Approving an agent join request is superadmin-only.');
					return $base_url . '&tab=api_keys';
				}
				$request = self::load_join_request((int)($_POST['ajr_agent_join_request_id'] ?? 0), $session, $page_regex);
				if (!$request) {
					return $base_url . '&tab=api_keys';
				}
				if ($request->is_expired()) {
					self::fail($session, $page_regex,
						'That join request has expired. Send it again from the node\'s Management Node page.');
					return $base_url . '&tab=api_keys';
				}
				if ($node->get('mgn_agent_public_key')) {
					// A second identity from a machine this plane provisioned, after
					// its agent was admitted, is something on that box minting a new
					// agent. First join wins; this one is refused and logged as an alarm.
					if (class_exists('CustomerCloudProvision')
							&& CustomerCloudProvision::for_machine_address((string)$request->get('ajr_source_ip'))) {
						error_log('ALARM agent join: a second join request from provisioned address '
							. $request->get('ajr_source_ip') . ' for node #' . $node->key . ' (' . $node->get('mgn_name')
							. '), which already has a connected agent. Request #' . $request->key . ' refused.');
					}
					self::fail($session, $page_regex,
						'This node already has a connected agent. Disconnect it first if you mean to replace it.');
					return $base_url . '&tab=api_keys';
				}
				// A join from a machine this plane created is checked with the
				// provider before a fingerprint comparison stands alone: the
				// instance must be running at the join's address, and this node
				// must be that machine's site or its host record.
				if (class_exists('ProvisionCustomerCloud')) {
					$approval = (new ProvisionCustomerCloud())->join_approval_check((string)$request->get('ajr_source_ip'), $node);
					if (!$approval['ok']) {
						self::fail($session, $page_regex, 'Join not approved. ' . $approval['reason']);
						return $base_url . '&tab=api_keys';
					}
				}
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/AgentChannelEndpoint.php'));
				$linked_host = AgentChannelEndpoint::approveJoin($request, $node);
				$host_note = $linked_host
					? ' It is this host\'s own agent, so host-scope work (site removal, certificates) now routes to it.'
					: '';
				$session->save_message(new DisplayMessage(
					'Agent connected. ' . $request->get('ajr_claimed_name') . ' (key '
					. AgentJoinRequest::display_fingerprint($request->get('ajr_fingerprint'))
					. ') is now this node\'s agent; it will pick the approval up on its next check.'
					. $host_note,
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=api_keys';
			}

			case 'reject_join': {
				if (!Access::decide(10, $session)) {
					self::fail($session, $page_regex, 'Rejecting an agent join request is superadmin-only.');
					return $base_url . '&tab=api_keys';
				}
				$request = self::load_join_request((int)($_POST['ajr_agent_join_request_id'] ?? 0), $session, $page_regex);
				if (!$request) {
					return $base_url . '&tab=api_keys';
				}
				$request->set('ajr_status', AgentJoinRequest::STATUS_REJECTED);
				$request->save();
				$session->save_message(new DisplayMessage(
					'Join request rejected. The node will be told on its next check and can send a fresh request.',
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=api_keys';
			}

			case 'unpair_agent': {
				// Forgetting the node's public key ends the channel from this
				// side. The node keeps its private key and will simply be told
				// it has not joined; reconnecting starts over from the node's
				// Management Node page.
				AgentChannelEndpoint::forgetAgent($node);
				$session->save_message(new DisplayMessage(
					'Agent disconnected. No job can run on this node until its agent pairs again.',
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=api_keys';
			}

			case 'save_node': {
				self::save_node($node);
				$session->save_message(new DisplayMessage(
					'Site saved successfully.', 'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=overview';
			}

			case 'delete_node': {
				if (!$node->key) {
					return $base_url;
				}
				if (($billing = $node->hosting_billing_refusal()) !== '') {
					$session->save_message(new DisplayMessage($billing, 'Error', $page_regex,
						DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
					return $base_url . '&tab=overview';
				}
				$node->hide();
				$session->save_message(new DisplayMessage(
					trim('Hidden from the dashboard. The site itself keeps running on its host, and every record is kept; '
						. 'Restore to Dashboard brings it back. ' . implode(' ', $node->removal_notes())), 'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return '/admin/server_manager';
			}

			case 'bring_back_hosted': {
				// A held Starter site whose late payment came in (HostedLateReturn).
				if (!$node->key) {
					return $base_url;
				}
				$steps = HostedLateReturn::bring_back($node, (int)$uid);
				self::ok($session, $page_regex, 'Bring back started. ' . implode(' ', $steps));
				return $base_url . '&tab=overview';
			}

			case 'decommission_node': {
				if (!$node->key) {
					return $base_url;
				}
				// Server-side guard behind the type-to-confirm modal: the pasted site
				// name must match the one derived from the node's own fields, or the
				// destructive job is not built.
				$expected = JobCommandBuilder::decommission_site_name($node);
				$typed = trim($_POST['confirm_site_name'] ?? '');
				if ($typed !== $expected) {
					$session->save_message(new DisplayMessage(
						'Type the exact site name to permanently delete it. Nothing was deleted.', 'Error',
						$page_regex, DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
					));
					return $base_url . '&tab=overview';
				}
				// The job's SUBJECT is the HOST's node — the machine that runs the
				// teardown — and the victim travels in the params so the result
				// processor finalizes the right record. Built first, so every
				// refusal (unpaired host, core too old, open jobs) lands before
				// anything is filed.
				// A held customer site is removed with no approval from the site,
				// so only the top level starts it.
				$held = !JobCommandBuilder::decommission_is_moved($node) && JobCommandBuilder::decommission_is_held($node);
				if (!$held && ($billing = $node->hosting_billing_refusal()) !== '') {
					$session->save_message(new DisplayMessage($billing, 'Error', $page_regex,
						DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
					return $base_url . '&tab=overview';
				}
				if ($held && !Access::decide(10, $session)) {
					$session->save_message(new DisplayMessage(
						'Removing a held customer site needs permission level 10. Nothing was deleted.', 'Error',
						$page_regex, DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
					));
					return $base_url . '&tab=overview';
				}
				$built = JobCommandBuilder::build_decommission_node($node, []);
				$host_node = JobCommandBuilder::decommission_host_node_for($node);
				$job = ManagementJob::createFromBuild($host_node->key, 'decommission_node', $built,
					['victim_node_id' => $node->key, 'site' => $expected] + ($held ? ['held_removal' => '1'] : []), $uid);
				// The victim goes quiet: its agent dies with the container, and
				// that death is a deliberate silence, not a node that broke.
				$node->set('mgn_agent_quiet_time', gmdate('Y-m-d H:i:s'));
				$node->save();
				$session->save_message(new DisplayMessage(
					JobCommandBuilder::decommission_is_moved($node)
						? 'Permanent deletion started. The domain was seen reaching the new server; the host now checks '
							. 'that it no longer reaches this site, and removes nothing if it still does or cannot be reached.'
						: ($held
							? 'Permanent deletion started. The host checks that it has held this site stopped for at least 55 days, '
								. 'and removes nothing otherwise. Once it verifies the site gone, its mail account is closed, its relay '
								. 'slot freed, its domain parked for its buyer and its record removed.'
							: 'Permanent deletion started. The site must approve its own removal on its Backups page; '
								. 'the record is removed once the host verifies the site gone.'), 'Success',
					$page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return self::jobUrl($job);
			}

			case 'remove_site_certificate': {
				// The certificate a removed old container left on its host. The
				// builder refuses anything but a name the host reports for this
				// row's domain that no live site there serves.
				$name = trim((string)($_POST['cert_name'] ?? ''));
				$built = JobCommandBuilder::build_remove_site_certificate($node, $name);
				$host_node = JobCommandBuilder::decommission_host_node_for($node);
				$job = ManagementJob::createFromBuild($host_node->key, 'remove_site_certificate', $built,
					['victim_node_id' => (int)$node->key], $uid);
				$session->save_message(new DisplayMessage(
					"Removing the certificate {$name} from {$host_node->get('mgn_name')}. The host keeps it if any "
						. 'enabled site there still uses it.', 'Success',
					$page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return self::jobUrl($job);
			}

			case 'restore_node': {
				if (!$node->key || !$node->get('mgn_delete_time')) {
					return $base_url;
				}
				$node->undelete();
				$session->save_message(new DisplayMessage(
					'Restored to the dashboard. Its agent is accepted again and monitoring resumes. Jobs cancelled when it '
						. 'was hidden stay cancelled, a removed provisioning record stays removed, and a parked domain stays parked.',
					'Success', $page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return $base_url . '&tab=overview';
			}

			case 'purge_node': {
				// Remove Permanently, from a live or a hidden node: the typed slug,
				// then NodeRemoval's guards, then every record the node owns.
				if (!$node->key) {
					return $base_url;
				}
				$typed = trim($_POST['confirm_slug'] ?? '');
				if ($typed !== (string)$node->get('mgn_slug')) {
					$session->save_message(new DisplayMessage(
						'Type the exact site slug to remove it permanently. Nothing was removed.', 'Error',
						$page_regex, DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
					));
					return $base_url . '&tab=overview';
				}
				if (($billing = $node->hosting_billing_refusal()) !== '') {
					$session->save_message(new DisplayMessage($billing, 'Error', $page_regex,
						DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
					return $base_url . '&tab=overview';
				}
				$ours = CloudAccounts::is_ours($node);
				$notes = NodeRemoval::remove($node, (string)($_POST['confirm_machine'] ?? ''), (int)$uid);
				$session->save_message(new DisplayMessage(
					trim('Removed permanently, with its jobs and history. '
						. ($ours ? '' : 'The site keeps running where it is hosted and is no longer managed from here. ')
						. implode(' ', $notes)), 'Success',
					$page_regex, DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return '/admin/server_manager';
			}
		}

		// Unreachable: dispatch() only calls run() for keys in $error_tab.
		return $base_url;
	}

	/** Apply the editable connection-settings fields from the overview form. */
	private static function save_node($node): void {
		$checks_were_off = (bool)$node->get('mgn_skip_joinery_checks');
		$editable_fields = [
			'mgn_name', 'mgn_slug', 'mgn_host', 'mgn_ssh_user', 'mgn_ssh_key_path',
			'mgn_ssh_port', 'mgn_container_name', 'mgn_container_user', 'mgn_web_root',
			'mgn_site_url', 'mgn_notes', 'mgn_enabled',
			'mgn_delete_local_after_upload', 'mgn_skip_joinery_checks',
			'mgn_uptime_enabled', 'mgn_uptime_check_type',
			'mgn_uptime_tcp_port', 'mgn_uptime_interval_seconds', 'mgn_cloud_account', 'mgn_alerts',
		];
		$bool_fields = ['mgn_enabled', 'mgn_delete_local_after_upload', 'mgn_skip_joinery_checks',
			'mgn_uptime_enabled'];
		// A node's place in a rollout; a post without the field leaves it as it is.
		if ($node->hosts_site() && array_key_exists('mgn_rollout_order', $_POST)) {
			$order = trim((string)$_POST['mgn_rollout_order']);
			$node->set('mgn_rollout_order', ctype_digit($order) && (int)$order > 0 && (int)$order <= 99999 ? (int)$order : null);
		}
		foreach ($editable_fields as $field) {
			if (in_array($field, $bool_fields, true)) {
				$node->set($field, !empty($_POST[$field]));
				continue;
			}
			if (isset($_POST[$field])) {
				$value = trim($_POST[$field]);
				if ($field === 'mgn_ssh_port' && $value === '') {
					$value = 22;
				}
				if (($field === 'mgn_uptime_tcp_port' || $field === 'mgn_uptime_interval_seconds') && $value === '') {
					$value = $field === 'mgn_uptime_interval_seconds' ? 300 : 0;
				}
				if ($field === 'mgn_cloud_account') {
					// "Not recorded" left as it is: nothing was chosen.
					if ($value === '') {
						continue;
					}
					$value = CloudAccounts::normalize_hosted_at($value);
					$node->set('mgn_hosted_at_stated_time', gmdate('Y-m-d H:i:s'));
				}
				if ($field === 'mgn_alerts' && !isset(ManagedNode::ALERTS[$value])) {
					$value = '';
				}
				$node->set($field, $value);
			}
		}
		// Clear the recorded monitoring fault so a corrected configuration stops
		// reporting the old problem immediately. The next check re-records it if
		// the fix did not actually work.
		$node->set('mgn_uptime_last_error', null);
		$node->prepare();
		$node->save();
		$node->load();
		// A node with the checks off was given no backup folder; with them on
		// it can be backed up, unless it is one we do not back up at all.
		if ($checks_were_off && !$node->get('mgn_skip_joinery_checks') && $node->get('mgn_web_root')
				&& !$node->backup_space() && !FleetBackupPolicy::not_included($node)) {
			$node->open_default_backup_space();
		}
	}

	/**
	 * Does this operator still owe a second-factor confirmation?
	 *
	 * True only when the account holds a factor and has not confirmed with it
	 * recently in this session — the platform's standing step-up rule (see
	 * docs/account_security.md). An account with no factor passes: the gate
	 * binds a factor the account has, it does not invent an enrollment
	 * requirement. The window is the session's, not the command's; asking for
	 * a fresh touch per command adds friction without adding protection.
	 */
	public static function step_up_required($session): bool {
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$account = new User($session->get_user_id(), TRUE);
		if (!$account->key) {
			return true;
		}
		return $session->user_has_second_factor($account) && !$session->has_recent_second_factor();
	}

	private static function ok($session, $page_regex, string $message): void {
		$session->save_message(new DisplayMessage(
			$message, 'Success', $page_regex,
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
	}

	private static function fail($session, $page_regex, string $message): void {
		$session->save_message(new DisplayMessage(
			$message, 'Error', $page_regex,
			DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
	}

	private static function jobUrl($job): string {
		return '/admin/server_manager/job_detail?job_id=' . $job->key;
	}


	/** Does this way of moving a copy's address take a DNS token? */
	private static function takes_dns_token(string $method): bool {
		return in_array($method, array(SiteCopyRunner::METHOD_PROXIED, SiteCopyRunner::METHOD_DNS), true);
	}

	/**
	 * The DNS driver for a site copy's switch-over, built from the token the
	 * owner typed into this form, for this request only. The host is the one
	 * the site's domain is delegated to: one that proxies for a move through
	 * the proxy, any this management node has a driver for to change the
	 * records. Null when $required is false and no token was given.
	 */
	private static function copy_dns_driver(ManagedNode $node, bool $required, string $method = SiteCopyRunner::METHOD_PROXIED,
			?SiteCopy $site_copy = null): ?DnsProvider {
		self::$copy_dns_typed = null;
		$domain = SiteCopyRunner::site_domain($node);
		if ($method === SiteCopyRunner::METHOD_DNS) {
			$key = $domain !== '' ? SiteCopyMethods::dns_host_key($domain) : '';
			$class = $key !== '' ? DnsDriverRegistry::get($key) : null;
			if ($class && $class::credentialMode() !== DnsProvider::CREDENTIAL_API) {
				$class = null;
			}
		} else {
			$class = $domain !== '' ? ProxiedOriginMove::driver_class_for($domain) : null;
		}
		$credential = array();
		$given = false;
		$missing = array();
		foreach ($class ? $class::credentialFields() : array() as $field => $spec) {
			$value = trim((string)($_POST['dns_cred_' . $field] ?? ''));
			$given = $given || $value !== '';
			if ($value === '') {
				$missing[] = (string)($spec['label'] ?? $field);
			}
			$credential[$field] = $value;
		}
		// Nothing typed: the token held since this switch-over's first press,
		// where there is one for this DNS host.
		if (!$given && $class && $site_copy) {
			$held = $site_copy->held_dns_credential($class);
			if ($held !== null) {
				return new $class($held['credential']);
			}
		}
		if (!$given && !$required) {
			return null;
		}
		if (!$class) {
			throw new SiteCopyException($method === SiteCopyRunner::METHOD_DNS
				? 'This site\'s DNS is at a host this management node has no driver for, so its records are changed by hand.'
				: 'This site\'s DNS is not at a host that proxies (Cloudflare), so its address cannot be moved through a proxy.');
		}
		if ($missing) {
			throw new SiteCopyException('Enter the ' . implode(', ', $missing) . '.');
		}
		self::$copy_dns_typed = array('class' => $class, 'credential' => $credential);
		return new $class($credential);
	}

	/** The DNS token typed into this request, for hold_typed_dns(); null when the driver came from a held one. */
	private static $copy_dns_typed = null;

	/**
	 * Hold the token typed for this press until the switch-over ends, so the
	 * presses after it do not ask again. Called only once the press it was
	 * typed for has worked.
	 */
	private static function hold_typed_dns(SiteCopy $site_copy): void {
		if (self::$copy_dns_typed !== null) {
			$site_copy->load();
			$site_copy->hold_dns_credential(self::$copy_dns_typed['class'], self::$copy_dns_typed['credential']);
			self::$copy_dns_typed = null;
		}
	}

	/** Load a live, still-pending join request, or fail with a message and return null. */
	private static function load_join_request(int $ajr_agent_join_request_id, $session, $page_regex) {
		if ($ajr_agent_join_request_id <= 0) {
			self::fail($session, $page_regex, 'No join request was named.');
			return null;
		}
		try {
			$request = new AgentJoinRequest($ajr_agent_join_request_id, TRUE);
		} catch (Exception $e) {
			self::fail($session, $page_regex, 'That join request no longer exists.');
			return null;
		}
		if ($request->get('ajr_delete_time')
			|| $request->get('ajr_status') !== AgentJoinRequest::STATUS_PENDING) {
			self::fail($session, $page_regex, 'That join request has already been decided.');
			return null;
		}
		return $request;
	}
}
