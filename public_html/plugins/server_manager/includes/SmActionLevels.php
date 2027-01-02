<?php
/**
 * The level each Server Manager page action needs (spec declared_permissions
 * WP6). A page opens at its header's level (the dashboard, node detail and
 * the job pages at 7: Q1, Q10, Q11); what a POST on it does needs its own:
 *
 *   7   a look: a job that reads a node and changes nothing on it (Q1)
 *   8   a change: run, restart, update, publish, cancel, save
 *   10  destructive or key-changing (Q8): restore, delete, purge, move or
 *       copy a site, reboot, root login, a join's trust, a credential, the
 *       data root's encryption, a release's archive
 *
 * A page asks refuse_post() before its handlers run. An action not named for
 * its page needs 10, so a new one is refused until it is placed.
 *
 * @version 1.37 - data_root_encrypt is gone: no action encrypts a data root
 * @version 1.36 - update_agent, the Upgrades page's button that has the site's own agent build itself, is 8 as Publish is
 * @version 1.35 - deleting a host's record (host_add) is level 10, as removing a node
 * @version 1.34 - php_sandbox, the switch for a machine's PHP fence, is gone
 * @version 1.33 - agent_left_accept clears a security incident (10)
 * @version 1.33 - php_sandbox_status (the state of a machine's PHP fence) is a look: 7; php_sandbox (its switch) is a change: 8
 * @version 1.32 - top_processes (what is using a machine's processor and memory) is a look: 7
 * @version 1.31 - kernel_module (asked from a session: is one kernel module loaded) is a look: 7
 * @version 1.30 - start_rollout and start_plan are gone: a rollout starts from the publish form (publish_upgrade)
 * @version 1.29 - start_plan (a rollout in the usual stages with no publish) is level 8, as start_rollout
 * @version 1.28 - disable_root_login and the three break_glass actions are gone (specs/remove_emergency_root_access.md)
 * @version 1.28 - package_signatures is level 7, as the other observe words
 * @version 1.27 - vault_unlocker_counts is level 7, as the other observe words
 * @version 1.26 - update_database is level 8, as apply_update
 * @version 1.25 - site_validations is level 7, as the other observe words
 * @version 1.24 - unlink (stop following an incident) is level 8, as triage
 * @version 1.23 - follow_plane_upgrade_source (Take releases from here) is level 8, as apply_update
 * @version 1.22 - start_rollout and stop_rollout are the Upgrades page's (publish_upgrade): the Staged rollout page is merged into it
 * @version 1.21 - use_reported_site_domain (Update the address) is level 8, as save_node, which it is a part of
 * @version 1.20 - mail_log_summary (Diagnostics, Logs: mail received) is a look: 7
 * @version 1.19 - retry_hosted_ai and hosted_ai_add_credit (node page AI credit box) are level 10
 * @version 1.18 - quiet_check (Diagnostics: is anyone busy on the machine) is a look: 7
 * @version 1.17 - auto_reboot (node page switch: when the Reboot When Quiet task may reboot the machine) is level 10, as Reboot
 * @version 1.16 - fleet_security retry_fix (Try again on a withdrawn package fix build) is level 8, as Withdraw
 * @version 1.15 - retry_hosted_mail (node page) and retry_provision (board) are level 10 (hosting_after_purchase E2, O1)
 * @version 1.14 - bring_back_hosted is level 10 (hosting_paid_launch O3)
 * @version 1.13 - suspend_site and unsuspend_site on the node page (10): an abuse call that stops a customer's site
 * @version 1.12 - mail_test_send is a change (8): it sends mail
 * @version 1.11 - mailbox_status is a look (7), as spam_learning_status, the word it widened, was
 * @version 1.10 - adopt_container_join on the dashboard (10)
 * @version 1.9 - discard_test_provision on the dashboard (10)
 * @version 1.8 - never_do_clear clears the never-do review list and resets what is expected (10)
 * @version 1.7 - approve_held_provision and refuse_held_provision on the dashboard (10)
 * @version 1.6 - never_do_accept clears a security incident (10)
 * @version 1.5 - v1_census removed with the v1 code
 * @version 1.4 - v1_census is a look (7); TEMPORARY (v1_key_retirement)
 * @version 1.3 - relay_status is a look (7)
 * @version 1.2 - largest_files is a look (7)
 * @version 1.1 - site_converger is a look (7)
 * @version 1.0
 */
final class SmActionLevels {

	const PAGES = array(
		'node_detail' => array(
			// Looks (7)
			'check_status' => 7, 'refresh_status' => 7, 'install_report' => 7, 'host_report' => 7, 'site_log' => 7, 'site_log_count' => 7,
			'log_table_tail' => 7, 'unit_journal' => 7, 'site_converger' => 7, 'disk_usage' => 7, 'largest_files' => 7, 'listening_sockets' => 7,
			'site_state_report' => 7, 'container_inventory' => 7, 'mailbox_status' => 7, 'relay_status' => 7, 'file_head' => 7,
			'schema_probe' => 7, 'page_probe' => 7, 'net_health' => 7, 'web_workers' => 7, 'vault_unlocker_counts' => 7, 'package_signatures' => 7, 'quiet_check' => 7, 'kernel_module' => 7, 'top_processes' => 7, 'php_sandbox_status' => 7, 'site_validations' => 7, 'edge_vs_origin' => 7, 'mail_log_summary' => 7,
			// Changes (8)
			'host_converge' => 8, 'install_security_updates' => 8, 'refresh_site_containers' => 8,
			'reset_failed_unit' => 8, 'restart_unit' => 8, 'unban_address' => 8, 'mail_test_send' => 8, 'restart_container' => 8, 'hold_container' => 8,
			'site_limits' => 8, 'outbound_limits' => 8, 'run_installer' => 8, 'reclaim_managed_file' => 8,
			'restore_release_file' => 8, 'repair_release_files' => 8, 'backup_run' => 8, 'save_backup_policy' => 8,
			'apply_update' => 8, 'apply_update_all_on_host' => 8, 'publish_upgrade' => 8, 'retry_install' => 8,
			'provision_ssl' => 8, 'run_plugin_installers' => 8, 'update_database' => 8, 'restart_agent' => 8, 'set_reverse_dns' => 8,
			'follow_plane_upgrade_source' => 8,
			'save_node' => 8, 'use_reported_site_domain' => 8,
			// Destructive or key-changing (10)
			'reboot_machine' => 10, 'auto_reboot' => 10, 'move_to_plane' => 10, 'recreate_site' => 10,
			'data_root_migrate' => 10, 'data_root_enrol' => 10, 'data_root_unlock' => 10, 'data_root_escrow_retire' => 10,
			'data_root_decrypt' => 10, 'data_root_rekey' => 10, 'data_root_escrow_excuse' => 10,
			'restore_database' => 10, 'restore_project' => 10, 'restore_chain' => 10, 'move_backup_storage' => 10,
			'adopt_cloud_server' => 10, 'save_api_credential' => 10, 'approve_join' => 10, 'reject_join' => 10,
			'unpair_agent' => 10, 'delete_node' => 10, 'decommission_node' => 10, 'remove_site_certificate' => 10,
			'purge_node' => 10, 'restore_node' => 10, 'never_do_accept' => 10, 'never_do_clear' => 10, 'agent_left_accept' => 10,
			'copy_new_server' => 10, 'copy_own_server' => 10, 'copy_on_host' => 10, 'copy_approve_join' => 10,
			'copy_again' => 10, 'copy_discard' => 10, 'copy_switch' => 10, 'copy_move' => 10,
			'copy_retry_start' => 10, 'copy_retry_settle' => 10, 'copy_go_back' => 10, 'copy_finish' => 10,
			// Stops a customer's hosted site and emails them why (HostedSuspensions).
			'suspend_site' => 10, 'unsuspend_site' => 10,
			// Starts a held customer site again after a late payment (HostedLateReturn).
			'bring_back_hosted' => 10,
			// Starts a hosted site's failed email setup again (hosting_after_purchase E2).
			'retry_hosted_mail' => 10,
			// AI credit (specs/hosted_ai_credit.md §3.8): a failed setup started
			// again, and credit added or taken off on the ledger.
			'retry_hosted_ai' => 10, 'hosted_ai_add_credit' => 10,
		),
		'index' => array(
			'adopt_join' => 10, 'adopt_provision_join' => 10, 'adopt_container_join' => 10, 'reject_join' => 10, 'reopen_join' => 10,
			'escrow_approve' => 10, 'escrow_refuse' => 10,
			'upgrade_host_sites' => 8, 'dismiss_provision' => 8,
			// Deletes a test site's server, DNS, mail, backups and records.
			'discard_test_provision' => 10,
			// A paid hosted order held over the per-buyer limit: a money and abuse call.
			'approve_held_provision' => 10, 'refuse_held_provision' => 10,
			// A paid site that failed before its server: activation again, or back to be built (O1).
			'retry_provision' => 10,
		),
		'job_detail' => array(
			'cancel_job' => 8, 'rerun_job' => 8, 'mark_job_lost' => 8,
		),
		// The publish page's own form; node detail's publish_upgrade above is the node's job.
		'publish_upgrade' => array(
			'publish_upgrade' => 8, 'toggle_keep' => 8, 'delete_upgrade' => 10, 'prune_archives' => 10,
			// Has this site's agent build itself: what a publish already does, without the release.
			'stop_rollout' => 8, 'update_agent' => 8,
		),
		'incident' => array('triage' => 8, 'analyze' => 8, 'note' => 8, 'unlink' => 8),
		'incidents' => array('triage' => 8),
		'host_add' => array('delete_host' => 10),
		'fleet_security' => array('start_run' => 8, 'stop_run' => 8, 'withdraw_fix' => 8, 'retry_fix' => 8),
	);

	/** The level a page's action needs; one not named for the page needs 10. */
	public static function level(string $page, string $action): int {
		return self::PAGES[$page][$action] ?? 10;
	}

	/**
	 * Why the session may not run the action, or null when it may. Asked
	 * through Access::decide(), so a refusal is recorded.
	 */
	public static function refusal(string $page, string $action, $session): ?string {
		$level = self::level($page, $action);
		if (Access::decide($level, $session)) {
			return null;
		}
		return 'That needs level ' . $level . ' (' . Access::levelName($level) . ').';
	}

	/**
	 * Before a page's handlers: a POST naming an action the session is below
	 * is refused with a message, back to $return_url, and nothing runs.
	 */
	public static function refuse_post(string $page, $session, string $return_url): void {
		if (!($_POST && isset($_POST['action']))) {
			return;
		}
		$refused = self::refusal($page, (string)$_POST['action'], $session);
		if ($refused === null) {
			return;
		}
		$session->save_message(new DisplayMessage($refused, 'Error', '/\/admin\/server_manager/',
			DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		header('Location: ' . $return_url);
		exit;
	}
}
