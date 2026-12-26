<?php
/** @joinery-admin level=7 */
/**
 * Server Manager - Job Detail
 * URL: /admin/server_manager/job_detail
 *
 * Shows job output with live polling for running jobs.
 *
 * @version 1.77 - a publish queued behind the agent's own build says which job it follows and how that ended
 * @version 1.76 - what a change to a site's limits, and a container stopped or started, left in force; a restart that cut
 *                 a job of the site's agent off says so
 * @version 1.75 - Security updates: a refresh that missed some package lists says a newer update may be missing
 * @version 1.74 - highlighted rows, lists and long lines use classes the page has rules for
 * @version 1.73 - php_sandbox is gone; a fence's details are php_sandbox_status alone
 * @version 1.72 - the page is drawn again whenever the job's status changes; Cancel pressed too late says so
 * @version 1.71 - php_sandbox_status and php_sandbox: the state of a machine's PHP fence and what switching it left
 * @version 1.70 - top_processes: what is using the machine's processor and memory, and what its kernel killed for memory
 * @version 1.69 - kernel_module: whether one named kernel module is loaded and what holds it
 * @version 1.68 - a publish rolled out to its first stage only says so
 * @version 1.67 - package_signatures: what the site's signature check says of core and of each plugin and theme, what is not signed first
 * @version 1.66 - Disk usage: what a file-backed data root sets aside on the main disk beside what is used inside it,
 *                and what /var/lib holds outside its named folders (disk_usage.sh 1.4)
 * @version 1.65 - no result card for disable_root_login: the word is gone (specs/remove_emergency_root_access.md)
 * @version 1.64 - Site log: a log the host keeps in the journal names its own unit (the agent's log as well as the converger's)
 * @version 1.63 - Mailbox status: each Setup check says which fix Setup offers for it
 * @version 1.62 - Web workers: the last day's requests and how many ran over 1, 10 and 30 seconds
 * @version 1.61 - vault_unlocker_counts: the vault and unlock-row counts, with the line that says whether anything needs doing
 * @version 1.60 - web_workers: slow requests since PHP started, or that the pool counts none
 * @version 1.59 - update_database: the migrations and schema changes the site's schema pass made, or that it had nothing to change
 * @version 1.58 - site_validations: the settings checks, failures first, each with the page that owns it
 * @version 1.57 - a failed job says when its machine booted while the job was running, and how the run before ended (host_report 1.60)
 * @version 1.56 - mail_log_summary: what the mail server complained of, and what is waiting to be sent
 * @version 1.55 - a unit_journal result says which part of the journal it is, or the one number a count asked for
 * @version 1.54 - mail_log_summary: mail handed over by programs on the server over its own mail port, as numbers; where the mail log begins
 * @version 1.53 - mail_log_summary: mail from the server's own accounts (own_mail); mailbox_status: what a domain does with mail for an address nobody created
 * @version 1.52 - a deploy-all publish's rollout is followed on the Upgrades page, where the Staged rollout page is merged
 * @version 1.51 - mailbox_status: the reports the site could not read this week (unread_reports), counts and the newest five
 * @version 1.50 - mail_log_summary: a blocklist refusal says which check listed it and the sending server's domain
 * @version 1.49 - mail_log_summary: what the site's Postfix did with its mail, counts and the newest 20 outcomes
 * @version 1.48 - mailbox_status: why each nameserver gave no clean answer (with ms and TCP 53), and each domain's arrival counts
 * @version 1.47 - saved messages are shown once, by the admin header (they were shown twice)
 * @version 1.46 - site_log host_converger: a host that logs the converger to the journal says so and points at unit_journal
 * @version 1.46 - quiet_check: quiet or busy, what said busy, and each signal's count
 * @version 1.45 - unban_address: the jail, the address and whether a ban was lifted
 * @version 1.44 - web_workers: the modules Apache loads, and whether HTTP/2 is among them
 * @version 1.43 - log_table_tail: an error read names the kind it was narrowed to
 * @version 1.42 - container_inventory: a Packages column, what each site runs of the sources a package fix can cover
 *                (our fix marked) and what its base took
 * @version 1.41 - mail_test_send: a Send a test message button on an ordinary domain's answer, and what the send did
 * @version 1.40 - mailbox_status: the domain list with a Check button each, and one domain's rows, flags, DNS and send outcomes
 * @version 1.39 - the site_log_count card names both logs it reads
 * @version 1.38 - no inline script: the reload is data-jy-reload-after, the poller assets/js/job-detail.js
 * @version 1.37 - an apply result's warnings (a role step that left the site on postgres) show as alerts on the card
 * @version 1.36 - a log_table_tail event read shows the vault windows paired and counted (VaultWindowHistory) above its rows
 * @version 1.35 - v1_census results removed with the v1 code; relay transport key shows kind and generation only
 * @version 1.34 - v1_census: key generations per column and unswept chain entries
 * @version 1.33 - v1_census results: what the site still holds on an old X25519 key (TEMPORARY, v1_key_retirement)
 * @version 1.32 - relay_status: the map's last check, with its outcome in words
 * @version 1.31 - relay_status results: this site's view of its mail relay
 * @version 1.30 - largest_files results: the site's biggest files, each with its folder, size and day
 * @version 1.29 - site_converger results: whether the site's converger is running, which part says why, then its log
 * @version 1.28 - disable_root_login results (agent 1.95.0): what sshd reads before and after, the reload, Match blocks
 * @version 1.27 - net_health and web_workers results (agent 1.93.0): a verdict line, then the counts
 * @version 1.26 - starting a deploy-all rollout on a page view is the server's own write (server_initiated_write)
 * @version 1.25 - a site_log_count result renders as a marker table under a line saying whether the read covered the window
 * @version 1.24 - a deploy-all publish not yet done describes its rollout's two stages (StagedRolloutRunner::deploy_all_description)
 * @version 1.23 - that publish reads 'published' once its job completes, and warns when it failed
 * @version 1.22 - an apply that Apply and publish follows with a publish says where that publish stands
 * @version 1.21 - an install_security_updates result says what it reloaded, what still serves old code, and a
 *                half-done package run finished first (install_security_updates.sh 1.2; fleet_security_patching WP3)
 * @version 1.20 - install_security_updates results (agent 1.87.0): what was installed, with old and new versions,
 *                 and any reboot or service restart still owed
 * @version 1.19 - the site state card reads the processed result (JobResultProcessor 1.96); a reading it does not
 *                 know is not called live
 * @version 1.18 - site_state_report results (agent 1.86.0): each site state directory's records
 * @version 1.17 - listening_sockets, container_inventory, spam_learning_status and reboot_machine results (agent 1.76.0)
 * @version 1.16 - Mark as failed on a running agent job: fails it as lost (ManagementJob::markLost) and frees the
 *                 node's queue; a result that arrives later still replaces it. No running job was ever stuck
 *                 past what a page could clear again (getjoinery job 536, 10-10). The hour-long-run warning
 *                 points at the button, not at a shell on the node.
 * @version 1.15 - a publish that asked to deploy to all managed nodes says what became of that: the nodes it
 *                 will reach, the rollout it started (loading the page starts it), or why it did not
 * @version 1.14 - a disk_usage result shows the data root's figures and biggest directories beside the site tree
 * @version 1.13 - a move_to_plane result renders as a card: which management node was asked, the name and the fingerprint
 * @version 1.12 - a page_probe that could not run shows the node's reason instead of "no report"
 * @version 1.11 - an apply_update job renders its structured apply result (versions, migrations, schema
 *                changes, plugins, deploy tier, rollback); restart_unit/_container, run_installer,
 *                file_head and schema_probe results render as cards
 * @version 1.10 - a finished job's result is folded through JobResultProcessor::process_if_due, so a failed
 *                 job is folded here as it is everywhere else
 * @version 1.9 - a reset_failed_unit result renders the unit's state before and after the reset
 * @version 1.8 - a unit_journal result renders the unit's verdict above its journal lines, and a
 *                disk_usage result renders two size tables — the site tree's biggest directories
 *                and the machine's usual ones
 * @version 1.7 - a log job whose result records read=false says so instead of dumping the flag
 * @version 1.6 - a site_log result renders its text as a log box and a log_table_tail result as a table,
 *                both through the redactor a second time (specs/agent_log_access.md §4); a pruned
 *                excerpt says so
 * @version 1.5 - the output box and the poll offset read $job->transcript(), so a script primitive's
 *                transcript is shown as text rather than as the envelope it travels in
 * @version 1.4 - re-run goes through ManagementJob::rerun(), so a primitive job re-runs its primitive
 * @version 1.3 - structured result display redacted too
 * @version 1.2
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAdminCsrf.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmSecretRedactor.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAssets.php'));

// Job pages open at 7 (Q11: output is redacted twice); acting on a job needs its own level.
$session = SessionControl::get_instance();
$session->set_return();
SmActionLevels::refuse_post('job_detail', $session, '/admin/server_manager/job_detail?job_id=' . (int)($_GET['job_id'] ?? 0));

$job_id = isset($_GET['job_id']) ? intval($_GET['job_id']) : 0;
if (!$job_id) {
	header('Location: /admin/server_manager/jobs');
	exit;
}

try {
	$job = new ManagementJob($job_id, TRUE);
	$job->assert_found();
} catch (Exception $e) {
	header('Location: /admin/server_manager/jobs');
	exit;
}

$post_action = ($_POST['action'] ?? '');

// Cancel and re-run are POST actions (a GET link is CSRF-triggerable), CSRF-validated.
if ($post_action === 'cancel_job' && in_array($job->get('mjb_status'), ['pending', 'queued'], true)) {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/job_detail?job_id=' . $job_id); exit; }
	$job->set('mjb_status', 'cancelled');
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->save();
	header('Location: /admin/server_manager/job_detail?job_id=' . $job_id);
	exit;
}

// A running agent job the node will not report: its agent restarted without
// saying it is idle (an agent before 1.72.0), or something nobody foresaw. Failed
// as lost, the same verdict the claim endpoint and the budget sweep give, so a
// result that arrives later still lands on it.
if ($post_action === 'mark_job_lost' && $job->get('mjb_status') === 'running' && $job->isPrimitiveJob()) {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/job_detail?job_id=' . $job_id); exit; }
	ManagementJob::markLost((int)$job->get('mjb_mgn_managed_node_id'),
		'Marked failed from the job page while it showed as running. What it did on the node is unknown: '
		. 'check the node before running it again. A result the node sends later replaces this.',
		(int)$job->key);
	header('Location: /admin/server_manager/job_detail?job_id=' . $job_id);
	exit;
}

// The job moved on between the page and the press.
if ($post_action === 'cancel_job' || $post_action === 'mark_job_lost') {
	$session->save_message(new DisplayMessage(
		'Nothing was changed: this job is ' . $job->get('mjb_status') . ' now.', 'Too late', '#^/admin/server_manager#',
		DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
	));
	header('Location: /admin/server_manager/job_detail?job_id=' . $job_id);
	exit;
}

// Handle re-run action
if ($post_action === 'rerun_job') {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/job_detail?job_id=' . $job_id); exit; }
	// The job model copies its own work — a primitive envelope or a step list —
	// so the page never has to know which shape it is looking at.
	try {
		$new_job = $job->rerun($session->get_user_id());
	} catch (ManagementJobException $e) {
		$session->save_message(new DisplayMessage(
			$e->getMessage(), 'Error', '#^/admin/server_manager#',
			DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
		header('Location: /admin/server_manager/job_detail?job_id=' . $job_id);
		exit;
	}
	header('Location: /admin/server_manager/job_detail?job_id=' . $new_job->key);
	exit;
}

// Fold the result if it has not been yet — the same rule the agent channel
// and the dashboard sweep apply, so a failed job is folded here too.
if (JobResultProcessor::process_if_due($job)) {
	$job->load();
}

// A publish that asked to deploy to all managed nodes: loading the page is a
// tick, so the rollout starts here as soon as the publish has completed. The
// server's own write: it starts only what the publish's POST asked for, as
// the AdvanceStagedRollouts task would.
$deploy_all = null;
if ($job->get('mjb_job_type') === 'publish_upgrade') {
	$deploy_all = StagedRolloutRunner::job_params($job);
	if (empty($deploy_all['deploy_all'])) {
		$deploy_all = null;
	} elseif (!isset($deploy_all['deploy_all_outcome']) && $job->get('mjb_status') === 'completed'
		&& (int)$job->get('mjb_mgn_managed_node_id') === (int)(ManagedNode::self_node()?->key)) {
		SystemBase::server_initiated_write(function () use ($job) { StagedRolloutRunner::deploy_all_for_publish($job); });
		$deploy_all = StagedRolloutRunner::job_params($job);
	}
}

// An apply that Apply and publish is to follow with a publish. The task
// starts the publish; this page only says where it stands.
$then_publish = ApplyAndPublish::followUp($job);

// A publish queued behind the site's own agent build (ApplyAndPublish::createPublishJob()).
$agent_ahead = ApplyAndPublish::agentUpdateAhead($job);

// Load node name
$node_name = 'Local';
$node_id = $job->get('mjb_mgn_managed_node_id');
if ($node_id) {
	try {
		$node = new ManagedNode($node_id, TRUE);
		$node_name = $node->get('mgn_name');
	} catch (Exception $e) {
		$node_name = "Node #{$node_id}";
	}
}

// Get display messages

$page = new AdminPage();
$page->admin_header([
	'menu-id' => 'server-manager',
	'page_title' => 'Job #' . $job->key,
	'readable_title' => 'Job Detail',
	'breadcrumbs' => $node_id
		? [
			'Server Manager' => '/admin/server_manager',
			$node_name => '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node_id,
			'Job #' . $job->key => '',
		]
		: [
			'Server Manager' => '/admin/server_manager',
			'Jobs' => '/admin/server_manager/jobs',
			'Job #' . $job->key => '',
		],
	'session' => $session,
]);


$status_class = match($job->get('mjb_status')) {
	'completed' => 'success',
	'failed' => 'danger',
	'running' => 'primary',
	'cancelled' => 'secondary',
	default => 'warning',
};
?>

<div class="card mb-3">
	<div class="card-body">
		<div class="row">
			<div class="col-md-6">
				<p><strong>Type:</strong> <?php echo htmlspecialchars(str_replace('_', ' ', $job->get('mjb_job_type'))); ?></p>
				<p><strong>Node:</strong> <?php echo htmlspecialchars($node_name); ?></p>
				<p><strong>Status:</strong> <span id="job-status" class="badge bg-<?php echo $status_class; ?>"><?php echo htmlspecialchars($job->get('mjb_status')); ?></span></p>
				<?php
				// mjb_current_step is the 0-based index of the step being executed;
				// translate to a user-facing "N of total" completed count.
				$total_steps = intval($job->get('mjb_total_steps'));
				$raw_current = intval($job->get('mjb_current_step'));
				$job_status = $job->get('mjb_status');
				if ($job_status === 'completed') {
					$done_steps = $total_steps;
				} elseif (in_array($job_status, ['failed', 'cancelled'])) {
					$done_steps = $raw_current; // steps before the failing one completed
				} else {
					$done_steps = $raw_current; // running: steps completed so far
				}
				?>
				<p><strong>Progress:</strong> <span id="job-progress"><?php echo $done_steps; ?></span> / <?php echo $total_steps; ?> steps</p>
			</div>
			<div class="col-md-6">
				<p><strong>Created:</strong> <?php echo $job->get_local('mjb_create_time', 'M j, Y g:i:s A'); ?></p>
				<?php if ($job->get('mjb_started_time')): ?>
					<p><strong>Started:</strong> <?php echo $job->get_local('mjb_started_time', 'M j, Y g:i:s A'); ?></p>
				<?php endif; ?>
				<?php if ($job->get('mjb_completed_time')): ?>
					<p><strong>Completed:</strong> <?php echo $job->get_local('mjb_completed_time', 'M j, Y g:i:s A'); ?></p>
				<?php endif; ?>
				<?php if ($job->get('mjb_started_time') && $job->get('mjb_completed_time')): ?>
					<?php $dur = strtotime($job->get('mjb_completed_time')) - strtotime($job->get('mjb_started_time')); ?>
					<p><strong>Duration:</strong> <?php echo $dur < 60 ? "{$dur}s" : round($dur / 60, 1) . ' min'; ?></p>
				<?php endif; ?>
			</div>
		</div>

		<?php if ($job->get('mjb_error_message')): ?>
			<div class="alert alert-danger mt-2">
				<strong>Error:</strong> <?php echo nl2br(htmlspecialchars($job->get('mjb_error_message'))); ?>
			</div>
			<?php
			// A failed job whose machine booted while it ran, as that machine's
			// last host report says (host_report 1.60): the restart is why.
			$restart_note = null;
			if ($job->get('mjb_status') === 'failed' && $job->get('mjb_started_time') && isset($node) && $node instanceof ManagedNode) {
				$restart_note = JobResultProcessor::restart_since($node, (int)strtotime($job->get('mjb_started_time') . ' UTC'),
					$job->get('mjb_completed_time') ? (int)strtotime($job->get('mjb_completed_time') . ' UTC') : time());
			}
			?>
			<?php if ($restart_note !== null): ?>
				<div class="alert alert-warning mt-2"><?php echo htmlspecialchars($restart_note); ?></div>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ($then_publish !== null): ?>
			<?php
			$tp_status  = (string)$job->get('mjb_status');
			$tp_outcome = (string)($then_publish['outcome'] ?? '');
			$tp_publish = (string)($then_publish['publish_status'] ?? '');
			?>
			<div class="jy-callout <?php echo $tp_outcome === 'refused' || in_array($tp_status, ['failed', 'cancelled'], true) || in_array($tp_publish, ['failed', 'cancelled'], true) ? 'jy-callout-warning' : 'jy-callout-info'; ?> mt-2">
				<strong>Then publish:</strong>
				<?php if ($tp_outcome === 'started'): ?>
					<?php
					$tp_job = (int)($then_publish['publish_job_id'] ?? 0);
					$tp_version = htmlspecialchars((string)($then_publish['version'] ?? ''));
					if ($tp_publish === 'completed') {
						echo 'published ' . $tp_version;
					} elseif (in_array($tp_publish, ['failed', 'cancelled'], true)) {
						echo 'the publish of ' . $tp_version . ' ' . ($tp_publish === 'failed' ? 'failed' : 'was cancelled');
					} else {
						echo 'publishing ' . $tp_version;
					}
					?>
					(<a href="/admin/server_manager/job_detail?job_id=<?php echo $tp_job; ?>">job #<?php echo $tp_job; ?></a>).
				<?php elseif ($tp_outcome === 'refused'): ?>
					not published — <?php echo htmlspecialchars((string)($then_publish['reason'] ?? '')); ?>.
				<?php elseif (in_array($tp_status, ['failed', 'cancelled'], true)): ?>
					nothing will be published, because this apply did not complete.
				<?php elseif ($tp_status === 'completed'): ?>
					the apply has finished; its publish starts within a minute if the apply succeeded. This page reloads until it does.
					<span hidden data-jy-reload-after="15"></span>
				<?php else: ?>
					once this apply brings the node to <?php echo htmlspecialchars((string)($then_publish['target'] ?? '')); ?>
					or later and succeeds, that version is published with these notes<?php echo !empty($then_publish['deploy_all']) ? (is_array($then_publish['deploy_stages'] ?? null) ? ' and rolled out to the nodes chosen' : ' and rolled out to the managed nodes') : ''; ?>.
				<?php endif; ?>
				<br><small><?php echo nl2br(htmlspecialchars((string)($then_publish['release_notes'] ?? ''))); ?></small>
			</div>
		<?php endif; ?>

		<?php if ($agent_ahead !== null): ?>
			<?php
			$aa_link = '<a href="/admin/server_manager/job_detail?job_id=' . (int)$agent_ahead['job_id'] . '">job #' . (int)$agent_ahead['job_id'] . '</a>';
			$aa_waits = !in_array($agent_ahead['status'], ApplyAndPublish::FINISHED, true);
			?>
			<div class="jy-callout <?php echo $agent_ahead['status'] === 'failed' ? 'jy-callout-warning' : 'jy-callout-info'; ?> mt-2">
				<strong>Agent first:</strong>
				<?php if ($aa_waits && $job->get('mjb_status') === 'pending'): ?>
					this publish waits for the agent update, <?php echo $aa_link; ?>, and runs under the agent that leaves running.
					<span hidden data-jy-reload-after="15"></span>
				<?php elseif ($agent_ahead['status'] === 'completed'): ?>
					the agent update ahead of this publish, <?php echo $aa_link; ?>, completed. Its page says whether a newer agent went in.
				<?php elseif ($aa_waits): ?>
					the agent update queued ahead of this publish is <?php echo $aa_link; ?>.
				<?php else: ?>
					the agent update ahead of this publish, <?php echo $aa_link; ?>, <?php echo htmlspecialchars($agent_ahead['status']); ?>; its page says why. The publish does not depend on it.
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ($deploy_all !== null): ?>
			<?php
			$da_status  = (string)$job->get('mjb_status');
			$da_outcome = (string)($deploy_all['deploy_all_outcome'] ?? '');
			$da_left    = (array)($deploy_all['deploy_all_left_out'] ?? []);
			?>
			<div class="jy-callout <?php echo $da_outcome === 'refused' || in_array($da_status, ['failed', 'cancelled'], true) ? 'jy-callout-warning' : 'jy-callout-info'; ?> mt-2">
				<strong>Rollout after this publish<?php echo is_array($deploy_all['deploy_stages'] ?? null) ? ' (' . count($deploy_all['deploy_stages']) . ' chosen node(s))' : ''; ?>:</strong>
				<?php if ($da_outcome === 'started'): ?>
					rollout started. <a href="/admin/server_manager/publish_upgrade">Follow it on the Upgrades page</a>.
				<?php elseif ($da_outcome === 'refused'): ?>
					not started — <?php echo htmlspecialchars((string)($deploy_all['deploy_all_reason'] ?? '')); ?>.
				<?php elseif (in_array($da_status, ['failed', 'cancelled'], true)): ?>
					nothing was deployed, because this publish did not complete.
				<?php elseif ($da_status === 'completed'): ?>
					waiting for the rollout already running to finish; this one starts after it.
					<a href="/admin/server_manager/publish_upgrade">Upgrades</a>
				<?php else: ?>
					<?php
					$da_plan  = StagedRolloutRunner::deploy_all_plan();
					$da_left  = $da_plan['left_out'];
					if (is_array($deploy_all['deploy_stages'] ?? null)) {
						$da_chosen = $deploy_all['deploy_stages'];
						$da_plan['nodes'] = array_values(array_filter($da_plan['nodes'], function ($n) use ($da_chosen) { return in_array((int)$n->key, $da_chosen, true); }));
					}
					echo htmlspecialchars(StagedRolloutRunner::deploy_all_description($da_plan, false));
					?>
				<?php endif; ?>
				<?php foreach ($da_left as $lo): ?>
					<br><small>Left out: <?php echo htmlspecialchars((string)($lo['name'] ?? '')); ?> — <?php echo htmlspecialchars((string)($lo['reason'] ?? '')); ?></small>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php
		// Detect stuck jobs
		if ($job->get('mjb_status') === 'pending') {
			$pending_seconds = time() - strtotime($job->get('mjb_create_time'));
			if ($pending_seconds > 120): ?>
				<div class="alert alert-warning mt-2">
					<strong>This job has been pending for <?php echo round($pending_seconds / 60); ?> minutes.</strong>
					<?php
					$agent = AgentHeartbeat::getLatest();
					$agent_online = $agent && $agent->is_online();
					if (!$agent_online): ?>
						The agent appears to be offline. Check that it is running:
						<code>sudo systemctl status joinery-agent</code>
					<?php else: ?>
						The agent is online but has not picked up this job. Another job may be running on the same node.
						<a href="/admin/server_manager/jobs?status=running">Check running jobs</a>.
					<?php endif; ?>
				</div>
			<?php endif;
		}

		// A queued install runs from this management node (the plane-side
		// install executor), not from a node agent: the Run Install Jobs task
		// spawns the worker on its next tick, so a wait of one cron interval is
		// normal and an agent-offline hint would point at the wrong machine.
		if ($job->get('mjb_status') === 'queued') {
			$queued_seconds = time() - strtotime($job->get('mjb_create_time'));
			if ($queued_seconds > 1200): ?>
				<div class="alert alert-warning mt-2">
					<strong>This install has been queued for <?php echo round($queued_seconds / 60); ?> minutes.</strong>
					It is run by this management node's install executor, which the Run Install Jobs scheduled task starts on its next tick.
					If the task is running and this persists, check <code>logs/install_executor.log</code> on this management node.
				</div>
			<?php endif;
		}

		if ($job->get('mjb_status') === 'running') {
			$running_seconds = time() - strtotime($job->get('mjb_started_time'));
			if ($running_seconds > 3600): ?>
				<div class="alert alert-warning mt-2">
					<strong>This job has been running for <?php echo round($running_seconds / 3600, 1); ?> hours.</strong>
					It may be stuck. If the node will not report it, <strong>Mark as failed</strong> frees the node for its next job.
				</div>
			<?php endif;
		}
		?>

		<div class="mt-2">
			<?php if (in_array($job->get('mjb_status'), ['pending', 'queued'], true)): ?>
				<form method="post" action="/admin/server_manager/job_detail?job_id=<?php echo $job->key; ?>" id="cancel_job_form" style="display:inline;">
					<input type="hidden" name="action" value="cancel_job">
					<?php echo SmAdminCsrf::field(); ?>
					<button type="button" class="btn btn-sm btn-warning" data-jy-confirm="Cancel this job?" data-jy-confirm-label="Cancel the job" data-jy-cancel-label="Keep it" data-jy-submit="cancel_job_form">Cancel</button>
				</form>
			<?php endif; ?>
			<?php if ($job->get('mjb_status') === 'running' && $job->isPrimitiveJob()): ?>
				<form method="post" action="/admin/server_manager/job_detail?job_id=<?php echo $job->key; ?>" id="mark_job_lost_form" style="display:inline;">
					<input type="hidden" name="action" value="mark_job_lost">
					<?php echo SmAdminCsrf::field(); ?>
					<button type="button" class="btn btn-sm btn-outline-danger" data-jy-confirm="Mark this job as failed? Do this only when the node is not going to report it: its agent or machine restarted, or it is long past its time. It is never run again by itself, and the node is free for its next job. If the node does report it later, its result replaces this." data-jy-submit="mark_job_lost_form">Mark as failed</button>
				</form>
			<?php endif; ?>
			<?php if (in_array($job->get('mjb_status'), ['completed', 'failed', 'cancelled'])): ?>
				<form method="post" action="/admin/server_manager/job_detail?job_id=<?php echo $job->key; ?>" style="display:inline;">
					<input type="hidden" name="action" value="rerun_job">
					<?php echo SmAdminCsrf::field(); ?>
					<button type="submit" class="btn btn-sm btn-outline-primary">Re-run</button>
				</form>
			<?php endif; ?>
		</div>
	</div>
</div>

<!-- Output -->
<div class="card mb-3">
	<div class="card-header"><strong>Output</strong></div>
	<div class="card-body">
		<pre id="job-output" class="svm-logbox"><?php echo htmlspecialchars(SmSecretRedactor::redact($job->transcript() ?: 'Waiting for output...')); ?></pre>
	</div>
</div>

<?php
// Show structured result if available
$result = $job->get('mjb_result');
if ($result) {
	$result_data = is_string($result) ? json_decode($result, true) : $result;
	$cut_off_line = '<div class="text-warning mt-1">The site\'s agent was still at work on a job when the container restarted, so that job was cut off. Run it again.</div>';
	$job_type    = (string)$job->get('mjb_job_type');
	if (is_array($result_data) && in_array($job_type, ManagementJob::LOG_EXCERPT_TYPES, true)
		&& array_key_exists('read', $result_data) && !$result_data['read']) {
		// The node completed the job but what came back was not a log envelope
		// (JobResultProcessor::process_site_log / process_log_table_tail).
		echo '<div class="card mb-3"><div class="card-body text-muted">The node completed this job but returned '
			. 'no readable log excerpt; the transcript above is everything it said.</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && !empty($result_data['pruned'])) {
		// The retention sweep kept the job and dropped the excerpt
		// (ManagementJob::purgeLogExcerpts).
		echo '<div class="card mb-3"><div class="card-body text-muted">The log excerpt this job returned has been '
			. 'removed by the retention sweep; the job itself is kept as the record that it ran.</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'apply_update' && is_array($result_data['apply'] ?? null)) {
		// The node's own structured account of the apply (APPLY_RESULT), then
		// the plane's probe of the version it now serves. The transcript above
		// stays for forensics.
		$a = $result_data['apply'];
		$h = function ($v) { return htmlspecialchars((string)$v); };
		$rb = $a['rolled_back'];
		$ok = $a['outcome'] === 'completed' && empty($rb['rolled_back']);
		echo '<div class="card mb-3"><div class="card-header"><strong>Apply result</strong> <small class="'
			. ($ok ? 'text-success' : 'text-danger') . '">— '
			. $h($a['version_before'] ?? '?') . ' → ' . $h($a['version_after'] ?? '?') . ', '
			. ($ok ? 'completed' : (!empty($rb['rolled_back']) ? 'rolled back at ' . $h($rb['step'] ?? 'an unnamed step') : 'did not complete'))
			. (!empty($a['self_updated']) ? '; the pipeline updated itself and re-ran' : '')
			. ', ' . (int)$a['duration_seconds'] . 's</small></div><div class="card-body">';
		if (!empty($rb['rolled_back']) && !empty($rb['schema_ahead_of_code'])) {
			echo '<div class="alert alert-warning small">The code was rolled back and the schema was not: migrations had already run. Upgrade forward rather than leaving the node here.</div>';
		}
		// A step that did not stop the upgrade but left something for a person,
		// said here where a rollout is judged, not only in the transcript.
		foreach ((array)($a['warnings'] ?? []) as $w) {
			echo '<div class="alert alert-warning small">' . $h($w) . '</div>';
		}
		$tier = $a['deploy_tier'];
		echo '<div>Deploy tier: <strong>' . $h(str_replace('_', ' ', $tier['verdict'])) . '</strong>'
			. ($tier['failed_tests'] ? ' — failed: ' . $h(implode(', ', $tier['failed_tests'])) : '') . '</div>';
		if (isset($result_data['version'])) {
			echo '<div>The site now serves version ' . $h($result_data['version'] ?? 'unknown') . '.</div>';
		}
		if (!empty($a['truncated'])) {
			echo '<div class="small text-muted">The lists below were cut to fit the node\'s report; the counts are the full ones. The transcript above has every line.</div>';
		}
		echo '<div class="mt-2"><strong>Migrations</strong> (' . (int)($a['migrations_total'] ?? count($a['migrations'])) . ')</div>';
		if ($a['migrations']) {
			echo '<ul class="small mb-1">';
			foreach ($a['migrations'] as $m) {
				echo '<li class="' . ($m['outcome'] === 'failed' ? 'text-danger' : '') . '">' . $h($m['version']) . ': ' . $h($m['outcome'])
					. ($m['rows'] !== null ? ', ' . (int)$m['rows'] . ' row(s)' : '') . '</li>';
			}
			echo '</ul>';
		}
		echo '<div class="mt-2"><strong>Schema changes</strong> (' . (int)($a['schema_changes_total'] ?? count($a['schema_changes'])) . ')</div>';
		if ($a['schema_changes']) {
			echo '<ul class="small mb-1">';
			foreach ($a['schema_changes'] as $c) { echo '<li>' . $h($c) . '</li>'; }
			echo '</ul>';
		}
		echo '<div class="mt-2"><strong>Plugins synced</strong> (' . (int)($a['plugins_total'] ?? count($a['plugins'])) . ')</div>';
		if ($a['plugins']) {
			echo '<ul class="small mb-0">';
			foreach ($a['plugins'] as $p) {
				echo '<li>' . $h($p['name']) . ': ' . $h($p['before'] !== '' ? $p['before'] : 'new') . ' → ' . $h($p['after']) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_log' && array_key_exists('text', $result_data)) {
		// The node redacted this before it left; the plane's redactor is the
		// second pass, as it is for every transcript shown here.
		$file = (string)($result_data['file'] ?? '');
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars(JobCommandBuilder::SITE_LOG_FILES[$file] ?? $file)
			. (!empty($result_data['previous']) ? ' (previous rotation)' : '')
			. '</strong> <small class="text-muted">— '
			. (!empty($result_data['journal'])
				? 'this host logs it to the journal: read it with unit_journal '
					. (JobCommandBuilder::SITE_LOG_JOURNAL_UNITS[$file] ?? 'joinery-host-converger')
				: (empty($result_data['present'])
				? 'not present on the node'
				: (int)($result_data['lines_returned'] ?? 0) . ' line(s)'
					. (!empty($result_data['truncated']) ? ', more in the file' : '')
					. ', ' . number_format((int)($result_data['size_bytes'] ?? 0)) . ' bytes on disk'
					. ', modified ' . htmlspecialchars((string)($result_data['modified_time'] ?? ''))))
			. '</small></div>';
		echo '<pre class="svm-logbox">' . htmlspecialchars(SmSecretRedactor::redact((string)$result_data['text'])) . '</pre></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_log_count' && is_array($result_data['markers'] ?? null)) {
		// Counts first, then whether they cover the whole window: a count from a
		// read that stopped short of 'since' is a floor, not an answer.
		$covers = !empty($result_data['covers_since']);
		echo '<div class="card mb-3"><div class="card-header"><strong>Error and scheduled-task log problem lines since '
			. htmlspecialchars((string)($result_data['since'] ?? '')) . '</strong> <small class="text-muted">— '
			. (empty($result_data['present']) ? 'no log on the node'
				: (int)($result_data['lines_in_window'] ?? 0) . ' line(s) in the window, read from '
					. htmlspecialchars(implode(', ', (array)($result_data['files_read'] ?? []))))
			. '</small></div><div class="card-body">';
		if ($covers) {
			echo '<div class="alert alert-success small py-2">The read reached back to '
				. htmlspecialchars((string)$result_data['covered_from']) . ': these counts cover the whole window.</div>';
		} else {
			echo '<div class="alert alert-warning small py-2">The read did not reach back to the start of the window'
				. ($result_data['covered_from'] !== '' ? ' (oldest line read: ' . htmlspecialchars((string)$result_data['covered_from']) . ')' : '')
				. ': ' . htmlspecialchars((string)($result_data['not_covered'] ?? '')) . '. The counts are a floor.</div>';
		}
		echo '<table class="table table-sm small mb-0"><thead><tr><th>Marker</th><th>Count</th><th>First</th><th>Last</th><th>Sample</th></tr></thead><tbody>';
		foreach (JobCommandBuilder::SITE_LOG_COUNT_MARKERS as $name => $label) {
			$m = $result_data['markers'][$name] ?? ['count' => 0];
			$count = (int)($m['count'] ?? 0);
			$sample = '';
			foreach ((array)($m['samples'] ?? []) as $line) {
				$sample .= '<div class="svm-break">' . htmlspecialchars(SmSecretRedactor::redact((string)$line)) . '</div>';
			}
			echo '<tr' . ($count ? ' class="svm-row-warn"' : '') . '><td>' . htmlspecialchars($label) . '</td><td>' . $count
				. '</td><td>' . htmlspecialchars((string)($m['first'] ?? '')) . '</td><td>' . htmlspecialchars((string)($m['last'] ?? ''))
				. '</td><td><small>' . $sample . '</small></td></tr>';
		}
		echo '</tbody></table></div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'log_table_tail' && isset($result_data['rows']) && is_array($result_data['rows'])) {
		$table   = (string)($result_data['table'] ?? '');
		$columns = is_array($result_data['columns'] ?? null) ? $result_data['columns'] : array();
		$ltt_event = (string)($result_data['event'] ?? '');
		$ltt_hours = $result_data['hours'] ?? null;
		if (array_key_exists($ltt_event, JobCommandBuilder::LOG_EVENTS)) {
			// The vault's window rows, paired and counted (agent_event_log_filter.md):
			// where each key was held, how it opened, why and when it ended.
			$vw = VaultWindowHistory::fromRows($result_data['rows']);
			$vw_tz = SessionControl::get_instance()->get_timezone();
			$vw_when = function ($t) use ($vw_tz) {
				if ($t === null || $t === '') { return ''; }
				$ts = strtotime((string)$t);
				return $ts ? LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $ts), 'UTC', $vw_tz, 'M j, g:i:s A') : '';
			};
			echo '<div class="card mb-3"><div class="card-header"><strong>Vault windows</strong> <small class="text-muted">— '
				. ($ltt_hours ? 'the last ' . (int)$ltt_hours . ' h' : 'the rows read')
				. (!empty($result_data['truncated']) ? ', cut to the size cap: older windows are missing' : '') . '</small></div>';
			echo '<div class="card-body py-2"><p class="mb-0">' . htmlspecialchars(VaultWindowHistory::summary($vw['totals'])) . '</p></div>';
			if ($vw['windows']) {
				echo '<div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr>'
					. '<th>Member</th><th>Scope</th><th>Opened</th><th>How</th><th>Held in</th><th>Closed</th><th>Why</th><th>Open for</th><th>Opens</th>'
					. '</tr></thead><tbody>';
				foreach ($vw['windows'] as $w) {
					$held = $w['holder'] . ($w['fallback'] ? ' (' . $w['fallback'] . ')' : '');
					$for = is_int($w['open_seconds']) ? gmdate($w['open_seconds'] >= 3600 ? 'G\h i\m' : 'i\m s\s', $w['open_seconds'])
						: (string)($w['open_seconds'] ?? '');
					echo '<tr' . ($w['holder'] === VaultAudit::HOLDER_POOL ? ' class="svm-row-warn"' : '') . '>'
						. '<td>' . (int)$w['user_id'] . ($w['borrowed'] ? ' <small>(app)</small>' : '') . '</td>'
						. '<td>' . htmlspecialchars((string)$w['scope']) . '</td>'
						. '<td>' . htmlspecialchars($w['opened_at'] === null ? 'before these rows' : $vw_when($w['opened_at'])) . '</td>'
						. '<td>' . htmlspecialchars((string)$w['via']) . '</td>'
						. '<td>' . htmlspecialchars($held) . '</td>'
						. '<td>' . htmlspecialchars($w['closed_at'] === null ? 'not yet' : $vw_when($w['closed_at'])) . '</td>'
						. '<td>' . htmlspecialchars((string)$w['reason']) . '</td>'
						. '<td>' . htmlspecialchars($for) . '</td>'
						. '<td>' . htmlspecialchars($w['unwraps'] === null ? '' : (string)$w['unwraps']) . '</td>'
						. '</tr>';
				}
				echo '</tbody></table></div>';
			}
			echo '</div>';
		}
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars(JobCommandBuilder::LOG_TABLES[$table] ?? $table)
			. (array_key_exists($ltt_event, JobCommandBuilder::LOG_EVENTS) ? ': ' . htmlspecialchars(JobCommandBuilder::LOG_EVENTS[$ltt_event]) : '')
			. (array_key_exists((string)($result_data['kind'] ?? ''), JobCommandBuilder::LOG_ERROR_KINDS)
				? ': ' . htmlspecialchars(JobCommandBuilder::LOG_ERROR_KINDS[(string)$result_data['kind']]) : '')
			. '</strong> <small class="text-muted">— ' . count($result_data['rows']) . ' newest row(s)'
			. ($ltt_hours ? ' of the last ' . (int)$ltt_hours . ' h' : '')
			. (!empty($result_data['truncated']) ? ', cut to the size cap' : '') . '</small></div>';
		echo '<div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr>';
		foreach ($columns as $c) { echo '<th>' . htmlspecialchars((string)$c) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ($result_data['rows'] as $row) {
			if (!is_array($row)) { continue; }
			echo '<tr>';
			foreach ($columns as $c) {
				$v = $row[$c] ?? null;
				if (is_bool($v)) { $v = $v ? 'true' : 'false'; }
				elseif ($v === null) { $v = ''; }
				elseif (!is_scalar($v)) { $v = json_encode($v); }
				echo '<td>' . htmlspecialchars(SmSecretRedactor::redact((string)$v)) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_converger' && !empty($result_data['read'])) {
		// The verdict first, in plain words: is this site's converger running,
		// and if not, which of its parts says why. The facts and the log below.
		$sc_tz = SessionControl::get_instance()->get_timezone();
		$sc_when = function ($t) use ($sc_tz) {
			return (is_int($t) && $t > 0)
				? LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $t), 'UTC', $sc_tz, 'M j, Y g:i A') : 'unknown';
		};
		$sc_now = is_int($result_data['now_unix'] ?? null) ? $result_data['now_unix'] : time();
		$sc_last = is_array($result_data['last_run'] ?? null) ? $result_data['last_run'] : array();
		$sc_cron = is_array($result_data['cron'] ?? null) ? $result_data['cron'] : array();
		$sc_code = is_array($result_data['code_check'] ?? null) ? $result_data['code_check'] : array();
		$sc_log = is_array($result_data['log'] ?? null) ? $result_data['log'] : array();
		$sc_at = $sc_last['at_unix'] ?? null;
		$sc_age_h = is_int($sc_at) ? intdiv(max(0, $sc_now - $sc_at), 3600) : null;
		if (empty($sc_last['present']) || !is_int($sc_at)) {
			$sc_verdict = 'The site has no record of a converger run.';
		} elseif ($sc_age_h < 25) {
			$sc_verdict = 'The converger ran ' . ($sc_age_h === 0 ? 'within the hour' : $sc_age_h . ' h ago') . ' (' . htmlspecialchars((string)($sc_last['outcome'] ?? 'unknown')) . ').';
		} else {
			$sc_verdict = 'The converger has not run for ' . intdiv($sc_age_h, 24) . ' day(s): a converge is due every day and the code check every hour.';
			if (empty($sc_cron['entry_present']) || empty($sc_cron['entry_runs_this_site'])) {
				$sc_verdict .= ' The container has no cron entry that runs it.';
			} elseif (($sc_cron['cron_running'] ?? null) === false) {
				$sc_verdict .= ' cron is not running in the container.';
			} elseif (($sc_cron['cron_running'] ?? null) === true) {
				$sc_verdict .= ' Its cron entry is there and cron is running, so cron has not loaded the entry:'
					. ' cron reloads its folder only when the folder\'s time changes, in whole seconds. Restarting the container makes cron load it.';
			}
		}
		echo '<div class="card mb-3"><div class="card-header"><strong>' . htmlspecialchars((string)($result_data['site'] ?? '')) . '\'s converger</strong>'
			. ' <small class="text-muted">— container ' . htmlspecialchars((string)($result_data['state'] ?? 'unknown')) . '</small></div>'
			. '<div class="card-body"><p class="mb-2">' . $sc_verdict . '</p><ul class="mb-0">'
			. '<li>Last run: ' . htmlspecialchars($sc_when($sc_at)) . ', ' . htmlspecialchars((string)($sc_last['outcome'] ?? 'unknown'))
			. (empty($result_data['stamp_present']) ? '; no converge stamp' : '') . '</li>'
			. '<li>Code check: ' . htmlspecialchars((string)($sc_code['state'] ?? 'unknown'))
			. ((string)($sc_code['at'] ?? 'unknown') !== 'unknown' ? ' at ' . htmlspecialchars((string)$sc_code['at']) : '') . '</li>'
			. '<li>Cron entry: ' . (empty($sc_cron['entry_present']) ? 'not there'
				: (empty($sc_cron['entry_runs_this_site']) ? 'there, but it does not run this site\'s converger' : 'there, written ' . htmlspecialchars($sc_when($sc_cron['entry_mtime_unix'] ?? null))))
			. '; cron folder last changed ' . htmlspecialchars($sc_when($sc_cron['folder_mtime_unix'] ?? null))
			. '; cron ' . (($sc_cron['cron_running'] ?? null) === true ? 'running' : (($sc_cron['cron_running'] ?? null) === false ? 'not running' : 'unknown')) . '</li>'
			. '<li>Log: ' . (empty($sc_log['present']) ? 'not there'
				: htmlspecialchars((string)($sc_log['size_bytes'] ?? 'unknown')) . ' bytes, last written ' . htmlspecialchars($sc_when($sc_log['mtime_unix'] ?? null))) . '</li>'
			. '</ul></div>';
		$lines = is_array($sc_log['lines'] ?? null) ? $sc_log['lines'] : array();
		if (count($lines) > 0) {
			echo '<pre class="svm-logbox">' . htmlspecialchars(SmSecretRedactor::redact(implode("\n", $lines))) . '</pre>';
		}
		echo '</div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'unit_journal' && !empty($result_data['read'])) {
		// The verdict first, because it is usually the whole answer: Result
		// names the kind of failure and exit_status is the number the unit
		// left behind. The journal is underneath for when it is not.
		$unit = (string)($result_data['unit'] ?? '');
		echo '<div class="card mb-3"><div class="card-header"><strong>' . htmlspecialchars($unit) . '</strong>'
			. ' <small class="text-muted">— ' . htmlspecialchars((string)($result_data['active_state'] ?? 'unknown'))
			. ' (' . htmlspecialchars((string)($result_data['sub_state'] ?? 'unknown')) . ')'
			. ', result ' . htmlspecialchars((string)($result_data['result'] ?? 'unknown'))
			. ', exit status ' . htmlspecialchars((string)($result_data['exit_status'] ?? 'unknown'));
		if (is_int($result_data['last_run_unix'] ?? null) && $result_data['last_run_unix'] > 0) {
			echo ', last ran ' . htmlspecialchars(LibraryFunctions::convert_time(
				gmdate('Y-m-d H:i:s', (int)$result_data['last_run_unix']), 'UTC',
				SessionControl::get_instance()->get_timezone(), 'M j, Y g:i A'));
		}
		echo '</small></div>';
		$lines = is_array($result_data['journal'] ?? null) ? $result_data['journal'] : array();
		// A window: which part of the journal this is, and how much of it. A
		// count: the one number that was asked for.
		$uj_tz = SessionControl::get_instance()->get_timezone();
		$uj_at = function ($unix) use ($uj_tz) {
			return htmlspecialchars(LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', (int)$unix), 'UTC', $uj_tz, 'M j, g:i A'));
		};
		$uj_window = is_array($result_data['window'] ?? null) ? $result_data['window'] : null;
		$uj_count = is_array($result_data['count'] ?? null) ? $result_data['count'] : null;
		if (!empty($result_data['window_not_applied'])) {
			echo '<div class="card-body"><strong>The node did not read the part of the journal that was asked for.</strong> '
				. 'Its release is older than the one that reads a window or counts a marker. Update the site, then ask again.</div>';
		} elseif ($uj_count !== null) {
			$uj_label = JobCommandBuilder::UNIT_JOURNAL_COUNT_MARKERS[(string)($uj_count['marker'] ?? '')] ?? '';
			echo '<div class="card-body"><strong>' . htmlspecialchars($uj_label) . ':</strong> '
				. (is_int($uj_count['matches'] ?? null) ? (int)$uj_count['matches'] . ' time' . ((int)$uj_count['matches'] === 1 ? '' : 's')
					: 'the node could not read the journal to the end')
				. ($uj_window !== null ? ' between ' . $uj_at($uj_window['start_unix']) . ' and ' . $uj_at($uj_window['end_unix'])
					. (is_int($uj_window['lines'] ?? null) ? ', out of ' . (int)$uj_window['lines'] . ' lines' : '') : '')
				. '. A count returns no lines.</div>';
		} elseif ($uj_window !== null && count($lines) === 0) {
			echo '<div class="card-body text-muted">The unit wrote nothing between ' . $uj_at($uj_window['start_unix'])
				. ' and ' . $uj_at($uj_window['end_unix']) . '.</div>';
		} elseif (count($lines) === 0) {
			echo '<div class="card-body text-muted">The node read no journal lines for this unit.</div>';
		} else {
			if ($uj_window !== null) {
				echo '<div class="card-body small text-muted">' . $uj_at($uj_window['start_unix']) . ' to ' . $uj_at($uj_window['end_unix'])
					. ': the first ' . count($lines) . (is_int($uj_window['lines'] ?? null) ? ' of ' . (int)$uj_window['lines'] : '')
					. ' lines. For the rest, ask for a shorter part.</div>';
			}
			echo '<pre class="svm-logbox">' . htmlspecialchars(SmSecretRedactor::redact(implode("\n", $lines))) . '</pre>';
		}
		echo '</div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'reset_failed_unit' && !empty($result_data['read'])) {
		$state = function ($s) {
			$s = is_array($s) ? $s : array();
			return htmlspecialchars((string)($s['active_state'] ?? 'unknown')) . ' ('
				. htmlspecialchars((string)($s['sub_state'] ?? 'unknown')) . '), result '
				. htmlspecialchars((string)($s['result'] ?? 'unknown'));
		};
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars((string)($result_data['unit'] ?? '')) . '</strong> <small class="text-muted">— '
			. (!empty($result_data['reset']) ? 'failed record cleared' : 'systemd did not accept the reset')
			. '</small></div><div class="card-body">'
			. '<div>Before: ' . $state($result_data['before'] ?? null) . '</div>'
			. '<div>After: ' . $state($result_data['after'] ?? null) . '</div>'
			. '<small class="text-muted">Clearing changes nothing that runs: a unit that is still broken fails again the next time it starts, and the next host report names it again.</small>'
			. '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'install_security_updates' && !empty($result_data['read'])) {
		// The nightly security updates, run now (agent 1.87.0): the outcome in
		// plain words, then each package that changed.
		$su_outcomes = array(
			'installed'          => 'security updates installed',
			'nothing_to_install' => 'nothing to install: the machine already had every update its policy allows',
			'failed'             => 'the updater reported an error',
			'busy'               => 'another package run held the lock; try again in a few minutes',
			'unavailable'        => 'this machine cannot run automatic updates',
		);
		$su_outcome = (string)($result_data['outcome'] ?? 'unknown');
		$su_count = (int)($result_data['upgraded_count'] ?? 0);
		echo '<div class="card mb-3"><div class="card-header"><strong>Security updates</strong> <small class="text-muted">— '
			. htmlspecialchars($su_outcomes[$su_outcome] ?? 'outcome unknown')
			. ($su_count > 0 ? ' (' . $su_count . ' package' . ($su_count === 1 ? '' : 's') . ')' : '')
			. '</small></div><div class="card-body">';
		if ((string)($result_data['reason'] ?? '') !== '') {
			echo '<div class="mb-2">' . htmlspecialchars((string)$result_data['reason']) . '</div>';
		}
		if (($result_data['apt_update'] ?? '') === 'failed') {
			echo '<div class="mb-2 text-warning">Not every package list could be refreshed, so a newer update may be missing.</div>';
		}
		if (!empty($result_data['reboot_required'])) {
			echo '<div class="mb-2 text-warning">An update asks for a reboot. It was not rebooted; the Reboot button on the node page does that.</div>';
		}
		if (!empty($result_data['repaired'])) {
			echo '<div class="mb-2">A package run left half done was finished first.</div>';
		}
		// The php-fpm binaries reloaded after the run, and any still on old code
		// (install_security_updates.sh 1.2): what decides whether the fix is live.
		$su_reloaded = $result_data['reloaded'] ?? null;
		if (is_array($su_reloaded) && $su_reloaded) {
			echo '<div class="mb-2">Reloaded so the new code serves: ' . htmlspecialchars(implode(', ', array_map('strval', $su_reloaded))) . '</div>';
		}
		$su_old = $result_data['still_on_old_code'] ?? null;
		if (is_array($su_old) && $su_old) {
			echo '<div class="mb-2 text-danger">Still serving the old code: ' . htmlspecialchars(implode(', ', array_map('strval', $su_old)))
				. '. It did not reload; restart the site, or its container, to put the fix in place.</div>';
		}
		$su_services = $result_data['services_needing_restart'] ?? null;
		if (is_array($su_services) && $su_services) {
			echo '<div class="mb-2 text-warning">Still running replaced code until restarted: '
				. htmlspecialchars(implode(', ', array_map('strval', $su_services))) . '</div>';
		}
		$su_rows = is_array($result_data['upgraded'] ?? null) ? $result_data['upgraded'] : array();
		if ($su_rows) {
			echo '<table class="table table-sm mb-0"><thead><tr><th>Package</th><th>Was</th><th>Now</th></tr></thead><tbody>';
			foreach ($su_rows as $row) {
				echo '<tr><td>' . htmlspecialchars((string)($row['package'] ?? '')) . '</td><td>'
					. htmlspecialchars((string)($row['from'] ?? '') !== '' ? (string)$row['from'] : 'new') . '</td><td>'
					. htmlspecialchars((string)($row['to'] ?? '')) . '</td></tr>';
			}
			echo '</tbody></table>';
			if (!empty($result_data['truncated'])) {
				echo '<small class="text-muted">The list stops at ' . count($su_rows) . '; ' . $su_count . ' packages changed in all.</small>';
			}
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_state_report' && !empty($result_data['read'])) {
		// What the machine's site state directories hold (agent 1.86.0): a
		// table per site, the plain records' values, every other record named
		// and sized only.
		$when = function ($t) use ($session) {
			return $t ? LibraryFunctions::convert_time(str_replace(array('T', 'Z'), array(' ', ''), (string)$t), 'UTC', $session->get_timezone(), 'M j, Y g:i:s A') : '';
		};
		echo '<div class="card mb-3"><div class="card-header"><strong>Site state records</strong> <small class="text-muted">— '
			. htmlspecialchars((string)($result_data['sites_dir'] ?? '')) . ' on this machine</small></div><div class="card-body">';
		$reading = $result_data['reading'] ?? null;
		if (is_array($reading)) {
			$reason = (string)($reading['reason'] ?? '');
			$what = $reason === 'copy' ? 'a dormant copy' . (!empty($reading['copy_of']) ? ' of node ' . (int)$reading['copy_of'] : '')
				: ($reason === 'switchover' ? 'frozen for a switch-over' : ($reason === '' ? 'live' : 'in a state this page does not know'));
			echo '<div class="mb-2">The agent reads its site, <strong>' . htmlspecialchars((string)($reading['site'] ?? '')) . '</strong>, as ' . $what . '.'
				. (!empty($reading['error']) ? ' <span class="text-danger">' . htmlspecialchars((string)$reading['error']) . '</span>' : '') . '</div>';
		}
		$ss_sites = is_array($result_data['sites']) ? $result_data['sites'] : array();
		if (empty($result_data['exists'])) {
			echo '<div class="text-muted">There is no site state directory: no site here has been quiet or a copy.</div>';
		} elseif (!$ss_sites) {
			echo '<div class="text-muted">The directory holds no site\'s records.</div>';
		}
		foreach ($ss_sites as $ss) {
			$entries = is_array($ss['entries'] ?? null) ? $ss['entries'] : array();
			echo '<div class="mt-2"><strong>' . htmlspecialchars((string)($ss['site'] ?? '')) . '</strong>';
			if (!$entries) {
				echo ' <span class="text-muted">— an empty directory</span></div>';
				continue;
			}
			echo '</div><table class="table table-sm mb-2"><thead><tr><th>Record</th><th>Kind</th><th>Size</th><th>Mode</th><th>Root\'s</th><th>Changed</th><th>Value</th></tr></thead><tbody>';
			foreach ($entries as $e) {
				if (!empty($e['error'])) {
					echo '<tr><td><code>' . htmlspecialchars((string)($e['name'] ?? '')) . '</code></td><td colspan="6" class="text-danger">' . htmlspecialchars((string)$e['error']) . '</td></tr>';
					continue;
				}
				echo '<tr><td><code>' . htmlspecialchars((string)($e['name'] ?? '')) . '</code></td>'
					. '<td>' . htmlspecialchars((string)($e['kind'] ?? '')) . '</td>'
					. '<td>' . (isset($e['bytes']) ? (int)$e['bytes'] . ' B' : '') . '</td>'
					. '<td>' . htmlspecialchars((string)($e['mode'] ?? '')) . '</td>'
					. '<td>' . (array_key_exists('root_owned', $e) ? ($e['root_owned'] ? 'yes' : '<span class="text-danger">no</span>') : '') . '</td>'
					. '<td>' . htmlspecialchars($when($e['modified'] ?? '')) . '</td>'
					. '<td>' . (isset($e['value']) ? '<code>' . htmlspecialchars((string)$e['value']) . '</code>' : '') . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if (!empty($result_data['truncated'])) {
			echo '<div class="small text-muted">The node cut this short: it lists at most 100 sites and 64 records each.</div>';
		}
		echo '<small class="text-muted">Values are shown for the plain records only (the state line, copy_of, forward, and a host\'s quiet record and id block). The look secret, run spec, source key, vouched runs and history are named and sized, never read.</small>';
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'net_health' && !empty($result_data['read'])) {
		// Whether the machine drops packets or connections (agent 1.93.0): the
		// verdict, then each counter's change over the interval and its total.
		$secs = (int)($result_data['interval_seconds'] ?? 10);
		echo '<div class="card mb-3"><div class="card-header"><strong>Network health</strong> <small class="text-muted">— counts only, read twice ' . $secs . ' s apart</small></div>';
		echo '<div class="card-body"><p class="mb-2"><strong>' . htmlspecialchars((string)($result_data['verdict'] ?? '')) . '</strong></p>';
		$ctr = $result_data['counters'] ?? 'unknown';
		if (is_array($ctr) && $ctr) {
			echo '<table class="table table-sm mb-2"><thead><tr><th>Counter</th><th class="text-end">In the last ' . $secs . ' s</th><th class="text-end">Since boot</th></tr></thead><tbody>';
			foreach (JobResultProcessor::NET_HEALTH_COUNTERS as $k => $label) {
				if (!isset($ctr[$k])) { continue; }
				$drop = in_array($k, JobResultProcessor::NET_HEALTH_DROP_COUNTERS, true) && $ctr[$k]['per_interval'] > 0;
				echo '<tr' . ($drop ? ' class="text-danger"' : '') . '><td>' . htmlspecialchars(ucfirst($label)) . '</td><td class="text-end">'
					. (int)$ctr[$k]['per_interval'] . '</td><td class="text-end">' . number_format((int)$ctr[$k]['total']) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$ct = $result_data['conntrack'] ?? 'absent';
		echo '<div class="small">Connection table: ' . (is_array($ct)
			? number_format((int)$ct['count']) . ' of ' . number_format((int)$ct['max']) . ' (' . (int)$ct['percent'] . '%)'
			: htmlspecialchars($ct === 'absent' ? 'not in use on this machine' : 'not read')) . '</div>';
		$web = $result_data['web_connections'] ?? 'unknown';
		if (is_array($web)) {
			$bits = array();
			foreach ($web as $state => $n) { $bits[] = htmlspecialchars($state) . ' ' . (int)$n; }
			echo '<div class="small">Connections on ports 80 and 443: ' . ($bits ? implode(', ', $bits) : 'none') . '</div>';
		}
		$qs = $result_data['listen_queues'] ?? 'unknown';
		if (is_array($qs)) {
			foreach ($qs as $q) {
				echo '<div class="small">Listener <code>' . htmlspecialchars((string)$q['address']) . ':' . (int)$q['port'] . '</code>: '
					. (int)$q['queued'] . ' waiting to be accepted, room for ' . (int)$q['limit'] . '</div>';
			}
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'quiet_check' && !empty($result_data['read'])) {
		// Whether anyone is busy on the machine: what the Reboot When Quiet task asks first.
		echo '<div class="card mb-3"><div class="card-header"><strong>Anyone busy</strong> <small class="text-muted">— the last 15 minutes; counts only</small></div>';
		echo '<div class="card-body"><p class="mb-2"><strong>' . htmlspecialchars($result_data['quiet']
			? 'Nobody is busy: an automatic reboot may go ahead.'
			: 'Busy: ' . JobResultProcessor::quiet_check_words($result_data) . '.') . '</strong></p>';
		$label = ['logins' => 'Logged in to the machine', 'signed_in' => 'Signed-in visitors', 'visits' => 'Page views (never busy)',
			'writes' => 'Forms sent from a browser', 'packages' => 'Package installs', 'installers' => 'Installers running',
			'site_work' => 'Backups and task runs', 'db_queries' => 'Database queries over 5 seconds', 'mail_sent' => 'Mail a person sent'];
		echo '<table class="table table-sm mb-0"><tbody>';
		foreach ($label as $k => $words) {
			$v = $result_data[$k] ?? 'unknown';
			$shown_v = is_int($v) ? (string)$v : ($v === 'not_reported' ? 'does not apply here' : 'could not be read');
			echo '<tr><th>' . htmlspecialchars($words) . '</th><td>' . htmlspecialchars($shown_v) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'update_database' && array_key_exists('reported', $result_data)) {
		// The site's schema pass alone (agent 1.150.3): what it changed.
		$ud_h = function ($v) { return htmlspecialchars((string)$v); };
		$ud_m = is_array($result_data['migrations'] ?? null) ? $result_data['migrations'] : array();
		$ud_s = is_array($result_data['schema_changes'] ?? null) ? $result_data['schema_changes'] : array();
		echo '<div class="card mb-3"><div class="card-header"><strong>Database update</strong></div><div class="card-body">';
		if (!empty($result_data['busy'])) {
			echo '<div class="alert alert-warning small">Another database update was running on the node, so this one did not start. Nothing was changed.</div>';
		} elseif (empty($result_data['reported'])) {
			echo '<div class="small text-muted">The run did not report what it changed. The transcript has every line. A run that was cut off at its time limit may still have finished its last statement on the node: run it again to see where the database stands.</div>';
		} elseif (!$ud_m && !$ud_s) {
			echo '<div>Nothing to change: the database already matched the release.</div>';
		}
		if ($ud_m) {
			echo '<div class="mt-2"><strong>Migrations</strong> (' . count($ud_m) . ')</div><ul class="small mb-1">';
			foreach ($ud_m as $m) {
				echo '<li class="' . (($m['outcome'] ?? '') === 'failed' ? 'text-danger' : '') . '">' . $ud_h($m['version'] ?? '') . ': ' . $ud_h($m['outcome'] ?? '')
					. (is_int($m['rows'] ?? null) ? ', ' . (int)$m['rows'] . ' row(s)' : '') . '</li>';
			}
			echo '</ul>';
		}
		if ($ud_s) {
			echo '<div class="mt-2"><strong>Schema changes</strong> (' . count($ud_s) . ')</div><ul class="small mb-0">';
			foreach ($ud_s as $c) { echo '<li>' . $ud_h($c) . '</li>'; }
			echo '</ul>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_validations' && !empty($result_data['read'])) {
		// The site's settings checks (agent 1.150.2): words only; the page that owns each says why.
		echo SiteValidationsResult::card_html($result_data);
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'web_workers' && !empty($result_data['read'])) {
		// Whether the web tier is out of workers (agent 1.93.0).
		echo '<div class="card mb-3"><div class="card-header"><strong>Web workers</strong> <small class="text-muted">— '
			. htmlspecialchars((string)($result_data['site'] ?? '') ?: 'no site') . ', read over loopback; counts only</small></div>';
		echo '<div class="card-body"><p class="mb-2"><strong>' . htmlspecialchars((string)($result_data['verdict'] ?? '')) . '</strong></p>';
		$fpm = $result_data['fpm'] ?? 'unknown';
		if (is_array($fpm)) {
			$cell = function ($v) { return $v === null ? '—' : (string)(int)$v; };
			// Slow requests (web_workers.sh 1.4). The pool counts one only
			// where it has a slow-request time; without one a 0 means nothing.
			$ww_slow_row = '';
			$ww_slow_s = $fpm['slowlog_seconds'] ?? null;
			if ($ww_slow_s === 0) {
				$ww_slow_row = '<tr><th>Slow requests since PHP started</th><td class="text-muted">not counted: this pool sets no slow-request time</td></tr>';
			} elseif (is_int($ww_slow_s) && ($fpm['slow_requests'] ?? null) !== null) {
				$ww_slow_row = '<tr><th>Slow requests since PHP started</th><td>' . $cell($fpm['slow_requests'])
					. ' that ran past ' . (int)$ww_slow_s . ' s</td></tr>';
			}
			echo '<table class="table table-sm mb-2"><tbody>'
				. '<tr><th>PHP pool</th><td>' . htmlspecialchars($fpm['pool'] ?: '—') . ' (' . htmlspecialchars($fpm['process_manager'] ?: '—') . ')</td></tr>'
				. '<tr><th>Busy / idle / ceiling</th><td>' . $cell($fpm['active']) . ' / ' . $cell($fpm['idle']) . ' / ' . $cell($fpm['max_children']) . '</td></tr>'
				. '<tr><th>Waiting for a worker now / most ever</th><td>' . $cell($fpm['listen_queue']) . ' / ' . $cell($fpm['max_listen_queue']) . '</td></tr>'
				. '<tr><th>Ceiling reached since PHP started</th><td>' . $cell($fpm['max_children_reached']) . ' time(s)</td></tr>'
				. '<tr><th>Most busy at once</th><td>' . $cell($fpm['max_active']) . '</td></tr>'
				. $ww_slow_row
				. '</tbody></table>';
		} else {
			echo '<div class="small text-muted">PHP-FPM: ' . htmlspecialchars($fpm === 'not_reported' ? 'no site on this machine' : 'its status page did not answer') . '</div>';
		}
		$ap = $result_data['apache'] ?? 'unknown';
		if (is_array($ap)) {
			$sbits = array();
			foreach ($ap['scoreboard'] as $k => $n) { if ($n > 0 && $k !== 'open_slot') { $sbits[] = str_replace('_', ' ', $k) . ' ' . (int)$n; } }
			echo '<div class="small">Apache: ' . (int)$ap['busy'] . ' busy, ' . (int)$ap['idle'] . ' idle of ' . (int)$ap['slots'] . ' slots'
				. ($sbits ? ' (' . htmlspecialchars(implode(', ', $sbits)) . ')' : '') . '</div>';
		} else {
			echo '<div class="small text-muted">Apache: ' . htmlspecialchars($ap === 'not_reported' ? 'no site on this machine' : 'its status page did not answer') . '</div>';
		}
		$mods = $result_data['apache_modules'] ?? 'unknown';
		if (is_array($mods) && $mods) {
			echo '<div class="small">HTTP/2 module: ' . (in_array('http2', $mods, true) ? 'loaded' : 'not loaded') . '</div>';
			echo '<details class="small mb-1"><summary>Apache modules (' . count($mods) . ')</summary>'
				. htmlspecialchars(implode(', ', $mods)) . '</details>';
		}
		$ev = $result_data['fpm_max_children_events_24h'] ?? 'unknown';
		echo '<div class="small">PHP hit its ceiling in the last day: ' . (is_int($ev) ? (int)$ev . ' time(s)' : 'not read') . '</div>';
		// The last day's requests by how long they took (web_workers.sh 1.5).
		$ww_rq = $result_data['requests_24h'] ?? 'unknown';
		if (is_array($ww_rq)) {
			echo '<div class="small">Requests in the last day: ' . (int)$ww_rq['total']
				. '. Over 1 second: ' . (int)$ww_rq['over_1s'] . '; over 10 seconds: ' . (int)$ww_rq['over_10s'] . '; over 30 seconds: ' . (int)$ww_rq['over_30s']
				. ((int)$ww_rq['untimed'] > 0 ? '; ' . (int)$ww_rq['untimed'] . ' logged with no time' : '') . '.'
				. (!empty($ww_rq['capped']) ? ' The node could not read the whole day (the log is larger than it reads, or was rotated more than once), so these count the newest part only.' : '') . '</div>'
				. '<div class="small text-muted">Counted from the times in the site\'s access log; no line of it leaves the node. This is every request, timed until its last byte is sent, so a large download to a slow visitor counts: it is not PHP\'s slow-request count above.</div>';
		} elseif ($ww_rq !== 'not_reported') {
			echo '<div class="small text-muted">Requests in the last day: not counted (the node does not say, or could not read the site\'s access log).</div>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'listening_sockets' && !empty($result_data['read'])) {
		// What the machine listens on (agent 1.76.0): a row per listener.
		$socks = $result_data['sockets'] ?? 'unknown';
		echo '<div class="card mb-3"><div class="card-header"><strong>Listening</strong> <small class="text-muted">— TCP sockets that listen and UDP sockets that are bound; no connections</small></div>';
		if (!is_array($socks)) {
			echo '<div class="card-body text-muted">The node could not read its sockets (ss is missing or did not answer).</div>';
		} elseif (!$socks) {
			echo '<div class="card-body text-muted">Nothing listens.</div>';
		} else {
			echo '<div class="card-body p-0"><table class="table table-sm mb-0"><thead><tr><th>Protocol</th><th>Address</th><th>Port</th><th>Program</th><th>Unit</th></tr></thead><tbody>';
			foreach ($socks as $r) {
				$fam = array('ipv4' => 'IPv4', 'ipv6' => 'IPv6', 'any' => 'IPv4 and IPv6')[$r['family'] ?? ''] ?? 'unknown';
				echo '<tr><td>' . htmlspecialchars(strtoupper((string)$r['proto'])) . '</td><td><code>' . htmlspecialchars((string)$r['address'])
					. '</code> <small class="text-muted">' . $fam . '</small></td><td>' . (int)$r['port'] . '</td><td>'
					. htmlspecialchars((string)$r['program'] ?: '—') . '</td><td>' . htmlspecialchars((string)$r['unit'] ?: '—') . '</td></tr>';
			}
			echo '</tbody></table></div>';
			if (!empty($result_data['truncated'])) {
				echo '<div class="card-body small text-muted">The first ' . count($socks) . ' are shown; the machine listens on more.</div>';
			}
		}
		echo '</div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'php_sandbox_status' && array_key_exists('read', $result_data)) {
		// The PHP service's fence (agent 1.155.0): its state.
		$psx = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		echo '<div class="card mb-3"><div class="card-header"><strong>PHP fence</strong> <small class="text-muted">— states, reasons and counts; no log line is read out</small></div><div class="card-body">';
		if (empty($result_data['read'])) {
			echo '<span class="text-muted">' . (($result_data['reason'] ?? '') !== '' ? $psx($result_data['reason']) : 'The node did not answer in a form that could be read.') . '</span>';
		} else {
			$ps_rows = array();
			$ps_rows[] = array('Fence', $result_data['state'] === 'fenced' ? 'on' : ($result_data['state'] === 'none' ? 'not on this kind of machine'
				: 'off' . ($result_data['reason'] !== '' ? ': ' . $result_data['reason'] : '')));
			$ps_rows[] = array('PHP binds system libraries', $result_data['binding'] === 'startup' ? 'at start-up only' : ($result_data['binding'] === 'none' ? 'not on this kind of machine'
				: 'from any page' . ($result_data['binding_reason'] !== '' ? ': ' . $result_data['binding_reason'] : '')));
			$ps_rows[] = array('Off switch', !empty($result_data['off_switch']) ? 'set (/etc/joinery/php-sandbox.off)' : 'not set');
			foreach (array('failed' => 'The fence failed its proof', 'binding_failed' => 'Start-up binding failed its proof') as $ps_key => $ps_label) {
				if (is_array($result_data[$ps_key] ?? null)) {
					$ps_rows[] = array($ps_label, 'on release ' . $result_data[$ps_key]['release'] . ': ' . $result_data[$ps_key]['reason']);
				}
			}
			foreach (array('silent' => 'Sites that have not proved the fence', 'binding_silent' => 'Sites that have not proved sealing') as $ps_key => $ps_label) {
				if (!empty($result_data[$ps_key])) {
					$ps_rows[] = array($ps_label, implode(', ', $result_data[$ps_key]));
				}
			}
			if ($result_data['state'] === 'fenced') {
				$ps_counts = array();
				foreach ($result_data['refusals'] as $ps_r) {
					$ps_counts[] = $ps_r['site'] . ': ' . (int)$ps_r['count'] . (!empty($ps_r['capped']) ? ' or more (only the last ' . (int)$ps_r['count'] . ' were counted)' : '');
				}
				if (!empty($result_data['refusals_sites_capped'])) {
					$ps_counts[] = 'more sites than were counted';
				}
				$ps_rows[] = array('Writes the fence refused since PHP last started', $ps_counts ? implode(', ', $ps_counts)
					: 'no site error log could be read');
			}
			echo '<table class="table table-sm mb-0"><tbody>';
			foreach ($ps_rows as $ps_row) {
				echo '<tr><th scope="row" style="width:22rem;">' . $psx($ps_row[0]) . '</th><td>' . $psx($ps_row[1]) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'top_processes' && array_key_exists('read', $result_data)) {
		// What is using the machine's processor and memory (agent 1.153.0).
		echo '<div class="card mb-3"><div class="card-header"><strong>Busiest programs</strong> <small class="text-muted">— by program name and systemd unit; no command line is read</small></div>';
		if (empty($result_data['read'])) {
			echo '<div class="card-body"><span class="text-muted">' . (($result_data['reason'] ?? '') === 'unreadable'
				? 'The node could not read its own list of processes.' : 'The node did not answer in a form that could be read.') . '</span></div>';
		} else {
			$tp_n = function ($v) { return is_int($v) ? $v : null; };
			$tp_size = function ($kb) {
				if (!is_int($kb)) { return 'unknown'; }
				return $kb >= 1048576 ? number_format($kb / 1048576, 1) . ' GiB' : ($kb >= 1024 ? number_format($kb / 1024) . ' MiB' : $kb . ' KiB');
			};
			$tp_age = function ($s) {
				if (!is_int($s)) { return 'unknown'; }
				return $s >= 172800 ? floor($s / 86400) . ' days' : ($s >= 7200 ? floor($s / 3600) . ' hours' : ($s >= 120 ? floor($s / 60) . ' minutes' : $s . ' seconds'));
			};
			$tp_pct = function ($v) { return is_int($v) ? $v . '%' : 'unknown'; };
			$tp_tz = $session->get_timezone();
			$tp_cpu = $result_data['cpu'];
			$tp_mem = $result_data['memory'];
			$tp_cpus = $tp_n($result_data['cpus']);
			$tp_window = is_int($result_data['window_ms']) ? number_format($result_data['window_ms'] / 1000, 1) . ' seconds' : 'a few seconds';

			// A verdict line first: where the processor's time went.
			$tp_busy = is_int($tp_cpu['idle_pct']) ? 100 - $tp_cpu['idle_pct'] : null;
			$tp_said = array();
			if ($tp_busy !== null) {
				$tp_said[] = 'The processor' . ($tp_cpus !== null && $tp_cpus > 1 ? 's were' : ' was') . ' <strong>' . (int)$tp_busy . '% busy</strong> over ' . htmlspecialchars($tp_window)
					. ': ' . htmlspecialchars($tp_pct($tp_cpu['user_pct'])) . ' programs, ' . htmlspecialchars($tp_pct($tp_cpu['system_pct'])) . ' the kernel, '
					. htmlspecialchars($tp_pct($tp_cpu['iowait_pct'])) . ' waiting on the disk, ' . htmlspecialchars($tp_pct($tp_cpu['steal_pct'])) . ' taken by the machine\'s own host.';
			}
			$tp_load = array_map(function ($l) { return is_float($l) || is_int($l) ? number_format((float)$l, 2) : 'unknown'; }, $result_data['load']);
			if (count($tp_load) === 3) {
				$tp_said[] = 'Load ' . htmlspecialchars(implode(', ', $tp_load)) . ' (1, 5 and 15 minutes)'
					. ($tp_cpus !== null && $tp_cpus > 0 ? ' on ' . (int)$tp_cpus . ' ' . ($tp_cpus === 1 ? 'processor' : 'processors') : '') . '.';
			}
			$tp_said[] = 'Memory: ' . htmlspecialchars($tp_size($tp_mem['available_kb'])) . ' free to use of ' . htmlspecialchars($tp_size($tp_mem['total_kb']))
				. (is_int($tp_mem['swap_total_kb']) && $tp_mem['swap_total_kb'] > 0 && is_int($tp_mem['swap_free_kb'])
					? '; swap ' . htmlspecialchars($tp_size($tp_mem['swap_total_kb'] - $tp_mem['swap_free_kb'])) . ' used of ' . htmlspecialchars($tp_size($tp_mem['swap_total_kb'])) : '') . '.';
			echo '<div class="card-body">';
			foreach ($tp_said as $tp_line) { echo '<div>' . $tp_line . '</div>'; }
			if (is_int($tp_cpu['steal_pct']) && $tp_cpu['steal_pct'] >= 20) {
				echo '<div class="text-warning mt-1">A fifth or more of the processor\'s time went to other machines on the same host: the slowness is not this machine\'s own work.</div>';
			}
			if (is_int($tp_cpu['iowait_pct']) && $tp_cpu['iowait_pct'] >= 20) {
				echo '<div class="text-warning mt-1">A fifth or more of the processor\'s time was spent waiting on the disk, which is what a machine short of memory does.</div>';
			}
			if (!empty($result_data['container'])) {
				echo '<div class="small text-muted mt-1">This agent runs inside a container: these are the container\'s own processes. Ask its host for the whole machine and for what the kernel killed.</div>';
			}
			echo '</div>';

			if ($result_data['units']) {
				echo '<div class="card-body border-top"><strong>By systemd unit</strong> <small class="text-muted">— each with everything running under it; 100% is one whole processor</small><div class="mt-1">';
				$tp_bits = array();
				foreach ($result_data['units'] as $tp_u) {
					$tp_bits[] = '<code>' . htmlspecialchars((string)$tp_u['unit']) . '</code> ' . htmlspecialchars($tp_pct($tp_u['cpu_pct']));
				}
				echo implode(', ', $tp_bits) . '</div></div>';
			}
			$tp_table = function ($title, $note, $rows) use ($tp_pct, $tp_size, $tp_age) {
				echo '<div class="card-body border-top pb-0"><strong>' . htmlspecialchars($title) . '</strong> <small class="text-muted">— ' . htmlspecialchars($note) . '</small></div>';
				if (!$rows) {
					echo '<div class="card-body pt-1 text-muted">None.</div>';
					return;
				}
				echo '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Program</th><th>Unit</th><th>Account</th><th>Processor</th><th>Memory</th><th>Running for</th></tr></thead><tbody>';
				foreach ($rows as $tp_r) {
					echo '<tr><td><code>' . htmlspecialchars((string)$tp_r['name']) . '</code></td><td>' . htmlspecialchars((string)$tp_r['unit']) . '</td><td>' . htmlspecialchars((string)$tp_r['user'])
						. '</td><td>' . htmlspecialchars($tp_pct($tp_r['cpu_pct'])) . '</td><td>' . htmlspecialchars($tp_size($tp_r['rss_kb'])) . '</td><td>' . htmlspecialchars($tp_age($tp_r['age_seconds'])) . '</td></tr>';
				}
				echo '</tbody></table></div>';
			};
			$tp_table('Using the most processor', 'over ' . $tp_window . '; 100% is one whole processor', $result_data['by_cpu']);
			$tp_table('Holding the most memory', 'memory each process holds now', $result_data['by_memory']);

			$tp_oom = $result_data['oom'];
			echo '<div class="card-body border-top">';
			if (empty($tp_oom['read'])) {
				echo '<span class="text-muted">' . (!empty($result_data['container'])
					? 'What the kernel killed for memory is its host\'s record and is not read here.' : 'The node could not read what its kernel killed for memory.') . '</span>';
			} else {
				$tp_days = is_int($tp_oom['days']) ? (int)$tp_oom['days'] . ' days' : 'week';
				$tp_count = $tp_n($tp_oom['count']);
				if ($tp_count === 0) {
					echo '<span class="text-success">The kernel killed nothing for memory in the last ' . htmlspecialchars($tp_days) . '.</span>';
				} else {
					echo '<strong class="text-warning">The kernel killed ' . ($tp_count === null ? 'processes' : (int)$tp_count . ' ' . ($tp_count === 1 ? 'process' : 'processes'))
						. ' for memory in the last ' . htmlspecialchars($tp_days) . '</strong>'
						. ($tp_count !== null && $tp_count > count($tp_oom['kills']) ? ' <small class="text-muted">— the last ' . count($tp_oom['kills']) . ' are shown</small>' : '');
					echo '<ul class="mb-0 mt-1">';
					foreach ($tp_oom['kills'] as $tp_k) {
						$tp_when = is_int($tp_k['at']) && $tp_k['at'] > 0
							? LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $tp_k['at']), 'UTC', $tp_tz, 'M j, g:i A') : 'at an unknown time';
						echo '<li>' . htmlspecialchars($tp_when) . ': <code>' . htmlspecialchars((string)$tp_k['name']) . '</code>'
							. ($tp_k['unit'] !== '-' && $tp_k['unit'] !== '?' ? ' in ' . htmlspecialchars((string)$tp_k['unit']) : '')
							. ', holding ' . htmlspecialchars($tp_size($tp_k['rss_kb'])) . '</li>';
					}
					echo '</ul>';
				}
			}
			echo '</div>';
		}
		echo '</div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'kernel_module' && array_key_exists('read', $result_data)) {
		// One named kernel module (agent 1.152.0): loaded or not, and what holds it.
		echo '<div class="card mb-3"><div class="card-header"><strong>Kernel module</strong> <small class="text-muted">— the one module asked about, and the modules built on it; nothing else about the machine\'s modules</small></div><div class="card-body">';
		if (empty($result_data['read'])) {
			$km_why = array(
				'container'  => 'This agent runs inside a container, whose kernel is its host\'s. Ask the host.',
				'unreadable' => 'The node could not read which modules its kernel has loaded.',
			)[$result_data['reason'] ?? ''] ?? 'The node did not answer in a form that could be read.';
			echo '<span class="text-muted">' . htmlspecialchars($km_why) . '</span>';
		} else {
			$km = htmlspecialchars((string)$result_data['module']);
			if (!empty($result_data['loaded'])) {
				$km_held = is_int($result_data['holder_count']) ? (int)$result_data['holder_count'] : null;
				$km_names = array_map('htmlspecialchars', array_map('strval', $result_data['holders']));
				$km_more = is_int($result_data['more']) && $result_data['more'] > 0 ? ' and ' . (int)$result_data['more'] . ' more' : '';
				echo '<div><code>' . $km . '</code> is <strong>loaded</strong>. '
					. ($km_held === null ? 'The node did not say how many things hold it.'
						: ($km_held === 0 ? 'Nothing holds it.' : $km_held . ' ' . ($km_held === 1 ? 'thing holds' : 'things hold') . ' it.'))
					. '</div>';
				echo '<div class="mt-1">' . ($km_names
					? 'Loaded modules built on it: <code>' . implode('</code>, <code>', $km_names) . '</code>' . $km_more . '.'
					: 'No loaded module is built on it' . ($km_held ? ': what holds it is a socket, a file or a device in use' : '') . '.') . '</div>';
			} elseif (!empty($result_data['built_in'])) {
				echo '<div><code>' . $km . '</code> is <strong>built into this kernel</strong>: always present, never loaded or unloaded, and a never-load entry cannot refuse it.</div>';
			} else {
				echo '<div><code>' . $km . '</code> is <strong>not loaded</strong>. '
					. (!empty($result_data['available']) ? 'This kernel has it and could load it.' : 'This kernel has no module of that name.') . '</div>';
			}
			echo '<div class="mt-1 small text-muted">' . (!empty($result_data['refused'])
				? 'This machine\'s never-load file refuses it.' : 'This machine\'s never-load file does not name it.') . '</div>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'container_inventory' && !empty($result_data['read'])) {
		// Every container on the host (agent 1.76.0), install.sh's and not.
		$list = $result_data['containers'] ?? 'unknown';
		$engine = array('docker' => 'Docker', 'podman' => 'the site container engine (Podman)')[$result_data['engine'] ?? ''] ?? 'its container engine';
		echo '<div class="card mb-3"><div class="card-header"><strong>Containers on this machine</strong> <small class="text-muted">— as ' . htmlspecialchars($engine) . ' lists them</small></div>';
		if ($list === 'none') {
			echo '<div class="card-body text-muted">This machine has no ' . htmlspecialchars($engine) . '.</div>';
		} elseif (!is_array($list)) {
			echo '<div class="card-body text-muted">' . htmlspecialchars(ucfirst($engine)) . ' did not answer, so the containers are not known.</div>';
		} elseif (!$list) {
			echo '<div class="card-body text-muted">No containers.</div>';
		} else {
			echo '<div class="card-body small text-muted">A site container is one install.sh made: its name is a site name and its SITENAME is its name. Removing a site, holding it stopped and restarting it act only on those; anything else here is someone else\'s and nothing on this plane touches it.</div>';
			echo '<div class="card-body p-0"><table class="table table-sm mb-0"><thead><tr><th>Container</th><th>Made by install.sh</th><th>Image</th><th>State</th><th>Mounts</th><th>Run spec</th><th>Packages</th></tr></thead><tbody>';
			foreach ($list as $c) {
				$mounts = $c['mounts'] ?? 'unknown';
				if (is_array($mounts)) {
					$parts = array();
					foreach ($mounts as $m) {
						$parts[] = htmlspecialchars((string)$m['type']) . ($m['name'] !== '' ? ' <code>' . htmlspecialchars((string)$m['name']) . '</code>' : '');
					}
					$mounts = $parts ? implode(', ', $parts) : 'none';
				} else {
					$mounts = 'unknown';
				}
				// What the site runs of the sources a package fix can cover, ours marked, and what its base took.
				$pk = $c['packages'] ?? null;
				if (is_array($pk)) {
					$parts = array();
					foreach ($pk as $src => $ver) {
						if ($ver === null) { continue; }
						$parts[] = htmlspecialchars((string)$src) . ' <code>' . htmlspecialchars((string)$ver) . '</code>'
							. (strpos((string)$ver, '+joinery') !== false ? ' (our fix)' : '');
					}
					$packages = $parts ? implode('<br>', $parts) : 'none';
				} else {
					$packages = $pk === 'unknown' ? 'unknown (not running)' : '-';
				}
				$bf = $c['base_fixes'] ?? null;
				if (is_array($bf)) {
					$parts = array();
					foreach ($bf as $src => $ver) { $parts[] = htmlspecialchars((string)$src) . ' ' . htmlspecialchars((string)$ver); }
					$packages .= '<br><span class="text-muted">base took: ' . implode(', ', $parts) . '</span>';
				} elseif ($bf === 'none') {
					$packages .= '<br><span class="text-muted">base took no fixes</span>';
				}
				echo '<tr' . (empty($c['install_sh']) ? ' class="svm-row-warn"' : '') . '><td><code>' . htmlspecialchars((string)$c['name']) . '</code></td><td>'
					. (!empty($c['install_sh']) ? 'yes' : '<strong>no</strong>') . '</td><td><code>' . htmlspecialchars((string)$c['image']) . '</code></td><td>'
					. htmlspecialchars((string)$c['state']) . '</td><td class="small">' . $mounts . '</td><td>' . (!empty($c['run_spec']) ? 'yes' : 'no') . '</td><td class="small">' . $packages . '</td></tr>';
			}
			echo '</tbody></table></div>';
			if (!empty($result_data['truncated'])) {
				echo '<div class="card-body small text-muted">The first ' . count($list) . ' are shown; the machine has more.</div>';
			}
		}
		echo '</div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'mailbox_status' && !empty($result_data['read']) && isset($result_data['domain'])) {
		// One hosted domain, read without changing anything: its Setup rows,
		// send protection, its DNS as the machine sees it beside the zone's own
		// nameservers, and how its mail left.
		$mbs_domain = (string)$result_data['domain'];
		echo '<div class="card mb-3"><div class="card-header"><strong>Mailbox: ' . htmlspecialchars($mbs_domain) . '</strong></div><div class="card-body">';
		if (!empty($result_data['refused'])) {
			echo '<div class="text-muted">' . htmlspecialchars($mbs_domain) . ' is not a mail domain of this site, so nothing was looked up.</div>';
		} else {
			$fl = $result_data['flags'] ?? array();
			$yn = function ($v) { return $v ? 'yes' : 'no'; };
			echo '<div>Send protection: <strong>' . ($fl['protected'] ? 'on' : 'off') . '</strong>; asked for: ' . $yn($fl['send_lock_requested'] ?? false)
				. '; sealed signing key: ' . $yn($fl['sealed_key_present'] ?? false)
				. (($fl['selector'] ?? '') !== '' ? ' (selector ' . htmlspecialchars($fl['selector']) . ')' : '')
				. '; owner set: ' . $yn($fl['owner_set'] ?? false) . ', with a vault: ' . $yn($fl['owner_has_vault'] ?? false)
				. '; forwarding from ' . htmlspecialchars((string)($fl['forwarding_subdomain'] ?? '')) . '.</div>';
			if (!empty($result_data['not_asked'])) {
				$na = array('fleet' => 'the fleet service', 'provider_api' => 'the mail provider\'s API');
				echo '<div class="small text-muted mt-1">Not asked, because this read changes nothing and calls nothing outside the machine: '
					. htmlspecialchars(implode(' and ', array_map(function ($k) use ($na) { return $na[$k] ?? $k; }, $result_data['not_asked'])))
					. '. Rows that needed them show unknown.</div>';
			}
			// Which fix Setup offers (mailbox_status.php 1.5.0): the kind, and a
			// button's name. What the fix holds stays on the node.
			$mbs_fix_words = array('action' => 'a button', 'command' => 'a root command', 'dns_record' => 'DNS records to publish', 'link' => 'a link', 'text' => 'instructions', 'none' => 'none');
			echo '<table class="table table-sm mt-2 mb-2"><thead><tr><th>Setup check</th><th>Status</th><th>Fix Setup offers</th></tr></thead><tbody>';
			foreach ($result_data['checks'] ?? array() as $c) {
				$mbs_fix_cell = '<span class="text-muted">not said</span>';
				if (is_array($c['fix'] ?? null) && $c['fix']) {
					$mbs_bits = array();
					foreach ($c['fix'] as $k) {
						$mbs_bits[] = ($mbs_fix_words[$k] ?? $k) . ($k === 'action' && !empty($c['fix_action']) ? ' (' . $c['fix_action'] . ')' : '');
					}
					$mbs_fix_cell = htmlspecialchars(implode(', ', $mbs_bits));
				}
				echo '<tr><td>' . htmlspecialchars($c['label'] !== '' ? $c['label'] : $c['id']) . ' <span class="text-muted small">' . htmlspecialchars($c['id']) . '</span></td><td>'
					. htmlspecialchars($c['status']) . '</td><td>' . $mbs_fix_cell . '</td></tr>';
			}
			echo '</tbody></table>';
			$verdicts = array('agree' => 'the machine agrees with the zone', 'node_differs' => 'the machine\'s answer differs from the zone (a stale cache, or a change still arriving)',
				'nameservers_disagree' => 'the zone\'s own nameservers disagree', 'zone_unreadable' => 'the zone\'s nameservers gave no clean answer', 'node_error' => 'the machine could not look it up');
			echo '<table class="table table-sm mb-2"><thead><tr><th>DNS name</th><th>This machine</th><th>The zone\'s nameservers</th><th>Reading</th></tr></thead><tbody>';
			foreach ($result_data['dns'] ?? array() as $r) {
				$node_cell = $r['node']['status'] === 'answer'
					? htmlspecialchars(implode(' | ', $r['node']['answer'])) . (is_int($r['node']['ttl_left']) ? ' <span class="text-muted small">(cached ' . $r['node']['ttl_left'] . ' s more)</span>' : '')
					: ($r['node']['status'] === 'no_answer' ? 'no answer <span class="text-muted small">(time left unknown)</span>' : 'lookup failed');
				$auth_cell = array();
				foreach ($r['authoritative'] as $a) {
					$auth_cell[] = htmlspecialchars($a['nameserver']) . ': ' . ($a['status'] === 'answer' ? htmlspecialchars(implode(' | ', $a['answer'])) : htmlspecialchars(JobResultProcessor::mailbox_ns_words($a)));
				}
				echo '<tr><td>' . htmlspecialchars($r['type'] . ' ' . $r['name']) . '</td><td class="small svm-break-all">' . $node_cell . '</td><td class="small svm-break-all">'
					. ($auth_cell ? implode('<br>', $auth_cell) : 'none found') . '</td><td class="small">' . htmlspecialchars($verdicts[$r['verdict']] ?? $r['verdict'])
					. '; the Setup tab reads ' . ($r['setup_reads'] === 'node' ? 'this machine' : 'the zone') . '</td></tr>';
			}
			echo '</tbody></table>';
			$so = $result_data['send_outcomes'] ?? null;
			if (is_array($so) && isset($so['error'])) {
				echo '<div class="small text-muted">How its mail left could not be read.</div>';
			} elseif (is_array($so)) {
				if (!$so) {
					echo '<div class="small text-muted">No mail sent as ' . htmlspecialchars($mbs_domain) . ' has been recorded.</div>';
				} else {
					echo '<table class="table table-sm mb-0"><thead><tr><th>How mail left</th><th>Count</th><th>Last</th></tr></thead><tbody>';
					foreach ($so as $o) {
						$what = $o['outcome'] === 'signed' ? 'signed here, d=' . $o['d'] . ($o['selector'] !== '' ? ', s=' . $o['selector'] : '')
							: ($o['outcome'] === 'unsigned' ? 'left unsigned here' . ($o['reason'] !== '' ? ' (' . $o['reason'] . ')' : '')
							: 'handed on to ' . ($o['provider'] !== '' ? $o['provider'] : 'another sender') . ', which signs it or not');
						echo '<tr><td>' . htmlspecialchars($what . ($o['path'] !== '' ? ' — ' . $o['path'] : '') . (!empty($o['test_mode']) ? ' (while email test mode was on)' : '')) . '</td><td>' . (is_int($o['count']) ? number_format($o['count']) : 'unknown')
							. '</td><td class="small">' . htmlspecialchars((string)$o['last_time']) . '</td></tr>';
					}
					echo '</tbody></table>';
				}
			}
			if (empty($fl['protected'])) {
				echo '<form method="post" action="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$job->get('mjb_mgn_managed_node_id') . '" class="mt-2">'
					. '<input type="hidden" name="action" value="mail_test_send"><input type="hidden" name="domain" value="' . htmlspecialchars($mbs_domain) . '">'
					. SmAdminCsrf::field()
					. '<button type="submit" class="btn btn-sm btn-outline-secondary">Send a test message</button> '
					. '<span class="small text-muted">One fixed message from ' . htmlspecialchars($mbs_domain) . ' to the probe mailbox, whose receiver records its SPF, DKIM and DMARC verdicts.</span></form>';
			} else {
				echo '<div class="small text-muted mt-2">Send protection is on, so a test message can only be sent from its owner\'s signed-in session: Send test message on the Setup page.</div>';
			}
			if (!empty($result_data['checked_at'])) {
				echo '<div class="small text-muted mt-1">Checked ' . htmlspecialchars(LibraryFunctions::convert_time(str_replace(array('T', 'Z'), array(' ', ''), $result_data['checked_at']), 'UTC', $session->get_timezone(), 'M j, Y g:i:s A')) . '.</div>';
			}
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'mail_log_summary' && !empty($result_data['read'])) {
		// What the site's Postfix did with its mail: compiled counts, and the
		// newest outcomes with their domains (never an address).
		$mls_h = is_int($result_data['hours'] ?? null) ? $result_data['hours'] : null;
		echo '<div class="card mb-3"><div class="card-header"><strong>Mail received' . ($mls_h ? ' (last ' . ($mls_h % 24 === 0 && $mls_h > 24 ? ($mls_h / 24) . ' days' : $mls_h . ' h') . ')' : '') . '</strong></div><div class="card-body">';
		$mls_refusals = array('no_postfix' => 'This site\'s mail is not received by a mail server on this machine (the Mailbox plugin is off, or mail comes through the relay), so there is no mail log to read.',
			'journal_unreadable' => 'The machine\'s journal could not be read.');
		if (!empty($result_data['refused'])) {
			echo '<div class="text-muted">' . htmlspecialchars($mls_refusals[$result_data['refused']] ?? 'The node refused.') . '</div>';
		} else {
			$c = $result_data['counts'];
			$rf = $c['refused'];
			$reason_words = array('blocklist' => 'on a blocklist', 'relay_denied' => 'for another domain (relay refused)', 'unknown_recipient' => 'no such address',
				'lookup_failure' => 'the address lookup failed (nothing arrives, nothing bounces)', 'tls' => 'encryption failed', 'other' => 'other');
			$outcome_words = array('delivered' => 'delivered', 'deferred' => 'deferred', 'handler_refused' => 'refused by the site', 'expired' => 'given up on', 'refused' => 'refused');
			echo '<div>Delivered <strong>' . number_format($c['delivered']) . '</strong>; waiting for a retry ' . number_format($c['deferred'])
				. '; given up on at the queue lifetime ' . number_format($c['expired'] ?? 0)
				. '; refused by the site\'s delivery handler ' . number_format($c['handler_refused']) . '; refused by the mail server ' . number_format(array_sum($rf)) . '.</div>';
			$parts = array();
			foreach ($rf as $k => $n) {
				if ($n > 0) { $parts[] = htmlspecialchars($reason_words[$k] ?? $k) . ': ' . number_format($n); }
			}
			if ($parts) {
				echo '<div class="small mt-1">Refused: ' . implode('; ', $parts) . '.</div>';
			}
			$matched_words = array('client' => 'the sending server\'s address', 'helo' => 'the name the sending server greeted with',
				'sender' => 'the sender\'s domain', 'other' => 'another check');
			$bl_parts = array();
			foreach (($c['blocklist_matched'] ?? array()) as $k => $n) {
				if ($n > 0) { $bl_parts[] = htmlspecialchars($matched_words[$k] ?? $k) . ': ' . number_format($n); }
			}
			if ($bl_parts) {
				echo '<div class="small mt-1">On a blocklist because of ' . implode('; ', $bl_parts) . '.</div>';
			}
			echo '<div class="small text-muted mt-1">' . number_format($result_data['connections']) . ' connections from other servers, '
				. number_format($result_data['dropped_connections']) . ' of which hung up before sending anything (scanners; not refusals).</div>';
			if ($result_data['recent']) {
				echo '<table class="table table-sm mt-2 mb-0"><thead><tr><th>Time (UTC)</th><th>Outcome</th><th>From</th><th>To</th></tr></thead><tbody>';
				foreach ($result_data['recent'] as $row) {
					$what = $outcome_words[$row['outcome']] ?? $row['outcome'];
					if ($row['outcome'] === 'refused') {
						$what .= ': ' . ($reason_words[$row['reason']] ?? $row['reason']) . ($row['code'] ? ' (' . $row['code'] . ')' : '');
						if ($row['reason'] === 'blocklist') {
							$what .= ', listed: ' . ($matched_words[$row['matched'] ?? 'other'] ?? 'another check')
								. (!empty($row['client_domain']) ? ', sending server at ' . $row['client_domain'] : '');
						}
					}
					echo '<tr><td class="small">' . htmlspecialchars(str_replace(array('T', 'Z'), array(' ', ''), $row['time'])) . '</td><td>' . htmlspecialchars($what)
						. '</td><td>' . htmlspecialchars($row['from_domain'] ?? '—') . '</td><td>' . htmlspecialchars($row['to_domain'] ?? '—') . '</td></tr>';
				}
				echo '</tbody></table>';
			}
			// Mail handed to the mail server on the machine itself. Only a
			// system account's (a scheduled job, a system notice) is shown; the
			// site's and a person's are a number each.
			$om = $result_data['own_mail'] ?? null;
			if (is_array($om)) {
				$own_words = array('delivered' => 'delivered to the site', 'handler_refused' => 'refused by the site', 'deferred' => 'waiting for a retry',
					'expired' => 'given up on', 'sent_out' => 'sent to another server', 'refused_out' => 'refused elsewhere', 'machine_mailbox' => 'left in a mailbox file on the machine');
				$own_parts = array();
				foreach ($om['counts'] as $k => $n) {
					if ($n > 0) { $own_parts[] = htmlspecialchars($own_words[$k] ?? $k) . ' ' . number_format($n); }
				}
				echo '<div class="mt-3"><strong>Mail from this server\'s own accounts</strong> (scheduled jobs, system notices): '
					. number_format($om['submitted']) . ' submitted' . ($own_parts ? '; ' . implode('; ', $own_parts) : '') . '.</div>';
				if ($om['site_submitted'] > 0 || $om['other_submitted'] > 0) {
					$site_parts = array();
					foreach (($om['site_counts'] ?? array()) as $k => $n) {
						if ($n > 0) { $site_parts[] = htmlspecialchars($own_words[$k] ?? $k) . ' ' . number_format($n); }
					}
					echo '<div class="small text-muted mt-1">The site and its members handed over ' . number_format($om['site_submitted'])
						. ($site_parts ? ' (' . implode('; ', $site_parts) . ')' : '') . ' and other accounts '
						. number_format($om['other_submitted']) . ' more; those are counted and never shown.</div>';
				}
				if (($om['loopback_submitted'] ?? 0) > 0) {
					$loop_parts = array();
					foreach ($om['loopback_counts'] as $k => $n) {
						if ($n > 0) { $loop_parts[] = htmlspecialchars($own_words[$k] ?? $k) . ' ' . number_format($n); }
					}
					echo '<div class="small text-muted mt-1">The site and its members, and any other program on this server, handed over ' . number_format($om['loopback_submitted'])
						. ' by connecting to its own mail server' . ($loop_parts ? ': ' . implode('; ', $loop_parts) : '') . '. Numbers only; none is shown.</div>';
				}
				if ($om['recent']) {
					echo '<table class="table table-sm mt-2 mb-0"><thead><tr><th>Time (UTC)</th><th>Outcome</th><th>From</th><th>To</th></tr></thead><tbody>';
					foreach ($om['recent'] as $row) {
						$to = $row['to_role'] !== null ? $row['to_role'] . ($row['to_domain'] !== null ? ' at ' . $row['to_domain'] : '')
							: ($row['to_domain'] !== null ? 'another address at ' . $row['to_domain'] : 'elsewhere');
						echo '<tr><td class="small">' . htmlspecialchars(str_replace(array('T', 'Z'), array(' ', ''), $row['time'])) . '</td><td>'
							. htmlspecialchars($own_words[$row['outcome']] ?? $row['outcome']) . '</td><td>'
							. htmlspecialchars($row['notice'] ? 'the mail server (a notice that a message failed)' : ($row['from_role'] ?? 'a system account'))
							. '</td><td>' . htmlspecialchars($to) . '</td></tr>';
					}
					echo '</tbody></table>';
				}
			}
			// What the mail server said was wrong with itself, and what is
			// waiting: compiled words and numbers, held to their lists on arrival.
			$mls_when = function ($v) { return $v === null ? '' : htmlspecialchars(str_replace(array('T', 'Z'), array(' ', ' UTC'), (string)$v)); };
			$mls_problems = is_array($result_data['problems'] ?? null) ? $result_data['problems'] : null;
			if ($mls_problems !== null) {
				echo '<h6 class="mt-3">What the mail server complained of</h6>';
				if (empty($mls_problems['rows'])) {
					echo '<div class="text-muted">Nothing: no warning, error or failure of its own in the window.</div>';
				} else {
					echo '<table class="table table-sm"><thead><tr><th>Program</th><th>Level</th><th>What</th><th>Times</th><th>First</th><th>Last</th></tr></thead><tbody>';
					foreach ($mls_problems['rows'] as $mls_row) {
						$mls_what = JobResultProcessor::MAIL_LOG_PROBLEM_REASONS[(string)($mls_row['reason'] ?? '')] ?? 'something else';
						$mls_kind = JobResultProcessor::MAIL_LOG_PROBLEM_SUBJECTS[(string)($mls_row['reason'] ?? '')] ?? '';
						echo '<tr><td>' . htmlspecialchars((string)($mls_row['program'] ?? '')) . '</td><td>'
							. htmlspecialchars((string)($mls_row['level'] ?? '') === 'delivery' ? 'failed delivery' : (string)($mls_row['level'] ?? '')) . '</td><td>'
							. htmlspecialchars(ucfirst($mls_what))
							. (($mls_row['subject'] ?? null) !== null ? ': ' . htmlspecialchars($mls_kind) . ' <code>' . htmlspecialchars((string)$mls_row['subject']) . '</code>' : '')
							. '</td><td>' . (int)($mls_row['count'] ?? 0) . '</td><td>' . $mls_when($mls_row['first'] ?? null) . '</td><td>'
							. $mls_when($mls_row['last'] ?? null) . '</td></tr>';
					}
					echo '</tbody></table>';
					if (!empty($mls_problems['more'])) {
						echo '<div class="small text-muted">And ' . (int)$mls_problems['more'] . ' more of rarer kinds.</div>';
					}
					echo '<div class="small text-muted">Counts only: the lines themselves stay on the server. A name is shown only when the '
						. 'server\'s own mail configuration holds it.</div>';
				}
			}
			$mls_queue = is_array($result_data['queue'] ?? null) ? $result_data['queue'] : null;
			if ($mls_queue !== null) {
				$mls_qc = is_array($mls_queue['counts'] ?? null) ? $mls_queue['counts'] : array();
				$mls_waiting = array_sum(array_map('intval', $mls_qc));
				echo '<h6 class="mt-3">Waiting to be sent</h6>';
				if ($mls_waiting === 0) {
					echo '<div class="text-muted">Nothing is waiting.</div>';
				} else {
					$mls_parts = array();
					foreach (array('deferred' => 'waiting for a retry', 'active' => 'being sent', 'incoming' => 'just arrived', 'hold' => 'on hold', 'other' => 'elsewhere') as $mls_k => $mls_label) {
						if (!empty($mls_qc[$mls_k])) { $mls_parts[] = (int)$mls_qc[$mls_k] . ' ' . $mls_label; }
					}
					echo '<div>' . $mls_waiting . ' message' . ($mls_waiting === 1 ? '' : 's') . ': ' . htmlspecialchars(implode(', ', $mls_parts)) . '.'
						. (isset(JobResultProcessor::MAIL_LOG_QUEUE_AGE_BANDS[(string)($mls_queue['oldest'] ?? '')])
							? ' The oldest has waited ' . htmlspecialchars(JobResultProcessor::MAIL_LOG_QUEUE_AGE_BANDS[(string)$mls_queue['oldest']]) . '.' : '')
						. (!empty($mls_queue['truncated']) ? ' Only the first 50,000 were read.' : '') . '</div>';
					$mls_why = array();
					foreach (JobResultProcessor::MAIL_LOG_QUEUE_REASONS as $mls_k => $mls_label) {
						if (!empty($mls_queue['deferred_reasons'][$mls_k])) { $mls_why[] = (int)$mls_queue['deferred_reasons'][$mls_k] . ' (' . $mls_label . ')'; }
					}
					if ($mls_why) {
						echo '<div>Recipients waiting for a retry: ' . htmlspecialchars(implode('; ', $mls_why)) . '.</div>';
					}
					echo '<div class="small text-muted">Totals only: this is the site\'s and its members\' mail, so no message is listed.</div>';
				}
			} elseif ($mls_problems !== null) {
				echo '<h6 class="mt-3">Waiting to be sent</h6><div class="text-muted">The server could not list its mail queue.</div>';
			}
			echo '<div class="small text-muted mt-2">' . (!empty($result_data['covers_window'])
				? 'The machine\'s journal covers the whole window.'
				: ($result_data['covers_from'] !== null
					? 'The machine\'s journal begins at ' . htmlspecialchars(str_replace(array('T', 'Z'), array(' ', ' UTC'), $result_data['covers_from'])) . '; zeros mean no mail came only from then on.'
					: 'How far back the machine\'s journal reaches could not be read.'))
				. (($result_data['mail_log_from'] ?? null) !== null
					? ' The oldest mail server line read is from ' . htmlspecialchars(str_replace(array('T', 'Z'), array(' ', ' UTC'), $result_data['mail_log_from'])) . '.'
					: ' No mail server line was found.')
				. (!empty($result_data['truncated']) ? ' Only the newest 50,000 journal entries were read.' : '')
				. ' A message the site deferred and later dropped counts as delivered here; the drop is in the site\'s error log.</div>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'mail_test_send' && !empty($result_data['read'])) {
		// One fixed test message to the probe mailbox: its token finds it at
		// the receiver, whose Authentication-Results header has the verdicts.
		echo '<div class="card mb-3"><div class="card-header"><strong>Test message</strong></div><div class="card-body">';
		$mts_refusals = array(
			'not_a_hosted_domain' => 'it is not a mail domain of this site',
			'protected'           => 'send protection is on: its mail leaves only from its owner\'s signed-in session (Send test message on the Setup page)',
			'email_test_mode'     => 'the site\'s email test mode is on, which would send it to the test mailbox instead',
			'email_dry_run'       => 'the site\'s email dry run is on',
			'too_soon'            => 'one was sent less than ten minutes ago',
			'busy'                => 'another test send for it is running',
			'no_rate_record'      => 'the site could not keep its record of when it last sent one',
		);
		if (($result_data['mailbox'] ?? '') === 'inactive') {
			echo '<div class="text-muted">The Mailbox plugin is not active on this site.</div>';
		} elseif (!empty($result_data['refused'])) {
			echo '<div>Not sent from ' . htmlspecialchars($result_data['domain']) . ': ' . htmlspecialchars($mts_refusals[$result_data['refused']] ?? 'refused')
				. (is_int($result_data['retry_after_seconds'] ?? null) ? ' (try again in ' . (int)ceil($result_data['retry_after_seconds'] / 60) . ' min)' : '') . '.</div>';
		} elseif (!empty($result_data['sent'])) {
			echo '<div>Sent from <strong>' . htmlspecialchars($result_data['from']) . '</strong> to <strong>' . htmlspecialchars($result_data['to']) . '</strong>'
				. ($result_data['transport'] !== '' ? ' through ' . htmlspecialchars($result_data['transport']) : '') . '.</div>'
				. '<div class="mt-1">Subject: <code>' . htmlspecialchars((string)$result_data['subject']) . '</code>. Its receiver records the SPF, DKIM and DMARC verdicts in the message\'s Authentication-Results header; look for this subject there.</div>';
		} else {
			echo '<div>The message did not go: ' . htmlspecialchars((string)$result_data['error']) . '</div>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && in_array($job_type, array('mailbox_status', 'spam_learning_status'), true) && !empty($result_data['read'])) {
		// Whether members' spam corrections reach the filter: counts only, and
		// the site's mail domains, each of which can be asked about on its own.
		echo '<div class="card mb-3"><div class="card-header"><strong>Spam learning</strong></div><div class="card-body">';
		if (($result_data['mailbox'] ?? '') !== 'active') {
			echo '<div class="text-muted">The Mailbox plugin is not active on this site.</div>';
		} else {
			$n = function ($v) { return is_int($v) ? number_format($v) : 'unknown'; };
			$c = $result_data['corrections'] ?? array();
			$k = $result_data['corpus'] ?? array();
			$p = $result_data['policy'] ?? array();
			echo '<div>Filing suspected spam: <strong>' . (!empty($p['filtering_enabled']) ? 'on' : 'off') . '</strong>; learning from what members mark: <strong>'
				. (!empty($p['learning_enabled']) ? 'on' : 'off') . '</strong></div>';
			echo '<div class="mt-2">Marked spam or not spam in the last ' . $n($result_data['window_days'] ?? null) . ' days: <strong>' . $n($c['recorded'] ?? null) . '</strong></div>'
				. '<ul class="mb-2"><li>taught: ' . $n($c['taught'] ?? null) . '</li>'
				. '<li>waiting for the next pass: ' . $n($c['pending_clear'] ?? null) . '</li>'
				. '<li>waiting for their owner to unlock their mail: ' . $n($c['pending_sealed'] ?? null) . '</li>'
				. '<li>never taught, because they were fetched from another mail server over IMAP: ' . $n($c['skipped_imap'] ?? null) . '</li></ul>';
			echo '<div>The spam filter has learned from ' . $n($k['spam_messages'] ?? null) . ' spam and ' . $n($k['ham_messages'] ?? null) . ' good messages ('
				. $n($k['tokens'] ?? null) . ' words), ' . (!empty($k['trained']) ? 'enough for its answer to count' : 'not yet enough for its answer to count')
				. (!empty($k['newest_token']) ? '; it last learned something on ' . htmlspecialchars(LibraryFunctions::convert_time(str_replace(array('T', 'Z'), array(' ', ''), $k['newest_token']), 'UTC', $session->get_timezone(), 'M j, Y g:i A')) : '')
				. '.</div>';
			if (!empty($result_data['domains'])) {
				echo '<div class="mt-3"><strong>Mail domains</strong></div><table class="table table-sm mb-0"><tbody>';
				foreach ($result_data['domains'] as $md) {
					echo '<tr><td>' . htmlspecialchars($md['domain']) . '</td><td class="small text-muted">' . ($md['enabled'] ? 'enabled' : 'disabled')
						. ($md['protected'] ? ', send protection on' : '') . htmlspecialchars(JobResultProcessor::mailbox_arrival_words($md)) . '</td><td>'
						. '<form method="post" action="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$job->get('mjb_mgn_managed_node_id') . '" class="jy-inline-form">'
						. '<input type="hidden" name="action" value="mailbox_status"><input type="hidden" name="domain" value="' . htmlspecialchars($md['domain']) . '">'
						. SmAdminCsrf::field()
						. '<button type="submit" class="btn btn-sm btn-outline-secondary py-0">Check this domain</button></form></td></tr>';
				}
				echo '</tbody></table>';
			}
			// Reports the site could not read in the last 7 days (WP4). Held to
			// their shapes when the job was processed and again here, and escaped:
			// anyone on the internet can file one.
			$ur = is_array($result_data['unread_reports'] ?? null) ? JobResultProcessor::mailbox_unread_reports($result_data['unread_reports']) : null;
			if ($ur !== null) {
				echo '<div class="mt-3"><strong>Reports not read</strong> <span class="text-muted small">(last 7 days)</span>: '
					. htmlspecialchars(JobResultProcessor::mailbox_unread_words($ur)) . '</div>';
				if ($ur['counts']) {
					echo '<table class="table table-sm mb-2"><tbody>';
					foreach ($ur['counts'] as $ur_domain => $ur_by) {
						$ur_parts = array();
						foreach ($ur_by as $ur_reason => $ur_count) {
							$ur_parts[] = str_replace('_', ' ', $ur_reason) . ': ' . number_format($ur_count);
						}
						echo '<tr><td>' . htmlspecialchars((string)$ur_domain) . '</td><td class="small text-muted">'
							. htmlspecialchars($ur_parts ? implode(' · ', $ur_parts) : 'none') . '</td></tr>';
					}
					echo '</tbody></table>';
				}
				if ($ur['newest']) {
					echo '<table class="table table-sm mb-0"><thead><tr><th>Arrived (UTC)</th><th>Kind</th><th>Why not read</th><th>From</th><th>Attachment</th></tr></thead><tbody>';
					foreach ($ur['newest'] as $ur_row) {
						$ur_att = array();
						if (isset($ur_row['payload_name'])) { $ur_att[] = $ur_row['payload_name']; }
						if (isset($ur_row['payload_type'])) { $ur_att[] = $ur_row['payload_type']; }
						if (isset($ur_row['payload_size'])) { $ur_att[] = number_format($ur_row['payload_size']) . ' bytes'; }
						if (isset($ur_row['payload_magic'])) { $ur_att[] = 'starts ' . $ur_row['payload_magic']; }
						if ($ur_row['raw_cut']) { $ur_att[] = 'original cut at the size cap'; }
						echo '<tr><td>' . htmlspecialchars(isset($ur_row['time']) ? str_replace(array('T', 'Z'), array(' ', ''), $ur_row['time']) : 'unknown') . '</td>'
							. '<td>' . htmlspecialchars($ur_row['kind']) . '</td>'
							. '<td>' . htmlspecialchars(str_replace('_', ' ', $ur_row['reason'])) . '</td>'
							. '<td>' . htmlspecialchars($ur_row['sender_domain'] ?? 'unknown') . '</td>'
							. '<td class="small">' . htmlspecialchars($ur_att ? implode(', ', $ur_att) : 'none') . '</td></tr>';
					}
					echo '</tbody></table>';
				}
			}
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'relay_status' && !empty($result_data['read'])) {
		// This site's view of its mail relay (agent 1.101.0): no addresses, no keys.
		$rs_when = function ($t) use ($session) {
			return ($t === '' || $t === null) ? 'never'
				: htmlspecialchars(LibraryFunctions::convert_time((string)$t, 'UTC', $session->get_timezone(), 'M j, g:i A'));
		};
		$rs_n = function ($v) { return is_int($v) ? number_format($v) : 'unknown'; };
		echo '<div class="card mb-3"><div class="card-header"><strong>Mail relay</strong></div><div class="card-body">';
		if (($result_data['mailbox'] ?? '') !== 'active') {
			echo '<div class="text-muted">The Mailbox plugin is not active on this site.</div>';
		} elseif (($result_data['relay'] ?? '') !== 'active') {
			echo '<div>This site has no enabled mail relay; mail is received here directly.</div>';
		} else {
			$v = $result_data['version']; $h = $result_data['health']; $t = $result_data['last_test'];
			$m = $result_data['map']; $p = $result_data['pickup']; $k = $result_data['transport_key'];
			$standing = array('current' => 'what this site ships', 'behind' => 'older than this site ships: Update it from the site\'s Relay section',
				'ahead' => 'newer than this site ships', 'unknown' => 'not known');
			echo '<div><strong>Relay version:</strong> ' . htmlspecialchars($v['running'] !== '' ? $v['running'] : 'not reported')
				. ' (' . htmlspecialchars($standing[$v['standing']] ?? 'not known') . ($v['shipped'] !== '' ? ', ' . htmlspecialchars($v['shipped']) : '') . ')'
				. '; seals to post-quantum keys: <strong>' . ($v['seals_post_quantum'] ? 'yes' : 'no') . '</strong>'
				. ' (' . htmlspecialchars((string)$result_data['route']) . ' relay)</div>';
			echo '<div><strong>Last health answer:</strong> ' . htmlspecialchars($h['state'] !== '' ? $h['state'] : 'none')
				. ($h['reason'] !== '' ? ' (' . htmlspecialchars($h['reason']) . ')' : '')
				. ($h['failure'] !== '' ? ', last failure ' . htmlspecialchars($h['failure']) : '')
				. ', ' . $rs_when($h['checked_time'])
				. (is_int($h['queue']) ? '; ' . $rs_n($h['queue']) . ' in the relay\'s mail queue' : '') . '</div>';
			$probe = array('passed' => 'came back clean', 'failed' => 'came back and FAILED', 'none' => 'none delivered recently');
			echo '<div><strong>Last Test Relay Health:</strong> ' . $rs_when($t['tested_time'])
				. '; leak test message ' . htmlspecialchars($probe[$t['probe_state']] ?? 'not known')
				. ($t['probe_time'] !== '' ? ' (' . $rs_when($t['probe_time']) . ')' : '') . '</div>';
			$reasons = array('pushed' => 'pushed', 'unchanged' => 'unchanged, nothing to push', 'no_address' => 'the relay has no address yet',
				'no_identity' => 'the relay row has no identity pin and cannot be reached', 'build_failed' => 'this site could not build the map',
				'bad_fragment' => 'this site built a map that is not valid', 'unreachable' => 'the relay could not be reached',
				'timeout' => 'the relay did not apply it in time', 'apply_error' => 'the relay could not apply it',
				'no_verdict' => 'the relay gave no answer about it', 'rejected' => 'the relay REJECTED it',
				'not_installed' => 'the relay accepted it but could not install it', 'stale_version' => 'the relay served an older map',
				'other' => 'an unexpected outcome');
			echo '<div class="mt-2"><strong>Map:</strong> push ' . $rs_n($m['version']) . ', ' . $rs_when($m['last_push_time']) . '</div>';
			if (($m['last_attempt_time'] ?? '') !== '') {
				$failed = ($m['last_attempt_result'] ?? '') === 'error';
				echo '<div' . ($failed ? ' class="text-danger"' : '') . '><strong>Last map check:</strong> ' . $rs_when($m['last_attempt_time']) . ', '
					. htmlspecialchars($reasons[$m['last_attempt_reason'] ?? ''] ?? 'not known') . '</div>';
			} else {
				echo '<div class="text-muted">Last map check: not recorded yet (a site on an older release does not record it).</div>';
			}
			echo '<div><strong>Pickup:</strong> last pull ' . $rs_when($p['last_pull_time']) . '; last pull that emptied the relay ' . $rs_when($p['last_drained_time'])
				. '; held on the relay: ' . $rs_n($p['held'])
				. ($p['alarm_time'] !== '' ? '; <span class="text-danger">pickup stopped, announced ' . $rs_when($p['alarm_time']) . '</span>' : '') . '</div>';
			$kinds = array('xwing' => 'post-quantum (X-Wing)', 'invalid' => 'malformed', 'none' => 'none yet');
			echo '<div><strong>Transport key:</strong> ' . htmlspecialchars($kinds[$k['kind']] ?? 'not known') . ', generation ' . $rs_n($k['generation']) . '</div>';
		}
		$in = $result_data['inbound'] ?? array();
		echo '<div class="mt-2"><strong>Mail stored:</strong> ' . $rs_n($in['last_hour'] ?? null) . ' in the last hour, ' . $rs_n($in['last_day'] ?? null)
			. ' in the last day; newest ' . $rs_when($in['newest_time'] ?? '') . '</div>';
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'reboot_machine' && !empty($result_data['read'])) {
		// The reboot (agent 1.76.0): scheduled, and whether it was seen to happen.
		echo '<div class="card mb-3"><div class="card-header"><strong>Reboot</strong></div><div class="card-body">';
		if (empty($result_data['scheduled'])) {
			echo '<div>Not rebooted: ' . htmlspecialchars((string)($result_data['reason'] ?? '')) . '</div>';
		} else {
			echo '<div>' . (!empty($result_data['already_scheduled']) ? 'A reboot was already scheduled; no second one was added.' : 'Scheduled ' . (int)($result_data['in_seconds'] ?? 0) . ' seconds after this job reported.') . '</div>';
			if (!empty($result_data['came_back_at'])) {
				echo '<div class="text-success mt-1">It came back: a host report at ' . htmlspecialchars(LibraryFunctions::convert_time((string)$result_data['came_back_at'], 'UTC', $session->get_timezone(), 'M j, g:i A'))
					. ' carried a new boot id.</div>';
			} else {
				echo '<div class="text-muted mt-1">Not yet seen to come back. This management node asks the machine for a host report every two minutes until one carries a new boot id.</div>';
			}
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'move_to_plane' && !empty($result_data['fingerprint'])) {
		$fp = (string)$result_data['fingerprint'];
		echo '<div class="card mb-3"><div class="card-header"><strong>Asked '
			. htmlspecialchars((string)($result_data['management_node'] ?? '')) . ' to adopt this machine</strong>'
			. ' <small class="text-muted">— as ' . htmlspecialchars((string)($result_data['claimed_name'] ?? '')) . '</small></div>'
			. '<div class="card-body">'
			. '<div>Key fingerprint: <code>' . htmlspecialchars(trim(chunk_split($fp, 4, ' '))) . '</code></div>'
			. '<small class="text-muted">Approve the request on that management node only if it shows exactly this fingerprint. '
			. 'Until then the machine stays here; once it is approved it says goodbye here and restarts onto the new one.</small>'
			. '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && in_array($job_type, array('restart_unit', 'restart_container'), true) && !empty($result_data['read'])) {
		$state = function ($s) {
			$s = is_array($s) ? $s : array();
			$bits = array();
			foreach ($s as $k => $v) { $bits[] = str_replace('_', ' ', $k) . ' ' . htmlspecialchars((string)$v); }
			return $bits ? implode(', ', $bits) : 'unknown';
		};
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars((string)($result_data['target'] ?? '')) . '</strong> <small class="text-muted">— '
			. (!empty($result_data['absent']) ? 'not on this machine; nothing was restarted'
				: (!empty($result_data['restarted']) ? 'restarted' : 'the restart was not accepted'))
			. '</small></div><div class="card-body">'
			. '<div>Before: ' . $state($result_data['before'] ?? null) . '</div>'
			. '<div>After: ' . $state($result_data['after'] ?? null) . '</div>'
			. (!empty($result_data['agent_job_cut_off']) ? $cut_off_line : '')
			. '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'site_limits' && !empty($result_data['read'])) {
		// The figures the site's run spec holds after the change, made or not.
		$sl_figure = function ($v) { return (string)$v !== '' ? htmlspecialchars((string)$v) : 'no limit'; };
		echo '<div class="card mb-3"><div class="card-header"><strong>' . htmlspecialchars((string)($result_data['site'] ?? ''))
			. '</strong> <small class="text-muted">— ' . (!empty($result_data['done']) ? 'limits changed' : 'the change was not finished') . '</small></div>'
			. '<div class="card-body"><div>On record for this site: memory ' . $sl_figure($result_data['memory'] ?? '')
			. ', CPU ceiling ' . $sl_figure($result_data['cpus'] ?? '') . ', disk allowance ' . $sl_figure($result_data['disk'] ?? '') . '</div>'
			. '<div>' . (!empty($result_data['restarted']) ? 'The site was restarted, so it sizes itself to its memory.'
				: (($result_data['reason'] ?? '') === 'restart_failed' ? 'Its restart did not finish.' : 'The site was not restarted.')) . '</div>'
			. (!empty($result_data['agent_job_cut_off']) ? $cut_off_line : '')
			. '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'hold_container' && ($result_data['container'] ?? '') !== '') {
		$hc_start = ($result_data['action'] ?? '') === 'start';
		echo '<div class="card mb-3"><div class="card-header"><strong>' . htmlspecialchars((string)$result_data['container'])
			. '</strong> <small class="text-muted">— ' . (!empty($result_data['done']) ? '' : 'not ') . ($hc_start ? 'started' : 'stopped') . '</small></div>'
			. '<div class="card-body">It is ' . htmlspecialchars((string)($result_data['state'] ?? 'unknown')) . ', and '
			. (!empty($result_data['held']) ? 'held: it does not start again by itself.' : 'not held.') . '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'unban_address' && !empty($result_data['read'])) {
		$ub_count = $result_data['unbanned'] ?? 'unknown';
		$ub_f2b = (string)($result_data['fail2ban'] ?? '');
		if (is_int($ub_count)) {
			$ub_line = $ub_count > 0 ? 'The ban is lifted.' : 'That address was not banned in this jail; nothing changed.';
		} else {
			$ub_line = $ub_f2b === 'absent' ? 'fail2ban is not installed on this machine.' : 'fail2ban did not say whether it lifted the ban.';
		}
		echo '<div class="card mb-3"><div class="card-header"><strong>Lift a ban</strong> <small class="text-muted">— '
			. htmlspecialchars((string)($result_data['address'] ?? '')) . ' in ' . htmlspecialchars((string)($result_data['jail'] ?? '')) . '</small></div>'
			. '<div class="card-body">' . htmlspecialchars($ub_line) . '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && in_array($job_type, array('run_installer', 'reclaim_managed_file'), true) && isset($result_data['ran'])) {
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars($job_type === 'reclaim_managed_file'
				? (JobCommandBuilder::FILE_HEAD_FILES[$result_data['file'] ?? ''] ?? (string)($result_data['file'] ?? '')) . ' — reset by ' . (string)($result_data['name'] ?? '')
				: (string)($result_data['name'] ?? ''))
			. '</strong> <small class="text-muted">— ' . (!empty($result_data['ran']) ? 'ran to its ok line' : 'did not complete') . '</small></div>';
		if (!empty($result_data['reclaim'])) {
			echo '<ul class="svm-list">';
			foreach ((array)$result_data['reclaim'] as $line) { echo '<li class="small">' . htmlspecialchars((string)$line) . '</li>'; }
			echo '</ul>';
		}
		$failures = is_array($result_data['failures'] ?? null) ? $result_data['failures'] : array();
		if ($failures) {
			echo '<ul class="svm-list">';
			foreach ($failures as $f) { echo '<li class="text-danger small">' . htmlspecialchars((string)$f) . '</li>'; }
			echo '</ul>';
		}
		echo '</div>';
		// The transcript below stays: the card says what the runner concluded.
	} elseif (is_array($result_data) && $job_type === 'file_head' && array_key_exists('text', $result_data)) {
		$file = (string)($result_data['file'] ?? '');
		echo '<div class="card mb-3"><div class="card-header"><strong>'
			. htmlspecialchars(JobCommandBuilder::FILE_HEAD_FILES[$file] ?? $file)
			. '</strong> <small class="text-muted">— ' . htmlspecialchars((string)($result_data['path'] ?? '')) . ', '
			. (empty($result_data['present'])
				? 'not present on the node'
				: (int)($result_data['lines_returned'] ?? 0) . ' line(s)'
					. (!empty($result_data['truncated']) ? ', more in the file' : '')
					. ', ' . number_format((int)($result_data['size_bytes'] ?? 0)) . ' bytes on disk'
					. ', modified ' . htmlspecialchars((string)($result_data['modified_time'] ?? '')))
			. '</small></div>';
		echo '<pre class="svm-logbox">' . htmlspecialchars(SmSecretRedactor::redact((string)$result_data['text'])) . '</pre>'
			. '<div class="card-footer small text-muted">A line whose setting names a credential is shown as the setting alone; the node never sent its value.</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'package_signatures' && !empty($result_data['read'])) {
		// Words and checked names only (agent 1.150.11): what the site's own signature check says.
		$ps_says = array(
			'signed' => 'signed', 'unsigned' => 'not signed', 'unknown_key' => 'signed by a key this site does not trust',
			'no_keys' => 'the site has no key to check against', 'tampered' => 'a file changed since signing',
			'extra_file' => 'a file the signing does not list', 'missing_file' => 'a signed file is missing',
			'unreadable' => 'the signing record cannot be read', 'unlogged' => 'signed, not shown in the public log',
			'unauthorized_keys' => 'changes the trusted keys without the authority to', 'wrong_release' => 'signing record is another release\'s',
			'unknown' => 'unknown',
		);
		$ps_word = function ($row) use ($ps_says) {
			$w = (string)($row['verdict'] ?? 'unknown');
			$text = $ps_says[$w] ?? 'unknown';
			if ($w === 'unknown_key') { $text .= !empty($row['retired']) ? ' (one it retired)' : ' (one it never held)'; }
			if (!empty($row['style'])) { $text .= '; holds only styling'; }
			return $text;
		};
		$ps_core = (string)($result_data['core'] ?? 'unknown');
		$ps_packages = is_array($result_data['packages'] ?? null) ? $result_data['packages'] : array();
		$ps_bad = $ps_core !== 'signed';
		foreach ($ps_packages as $ps_row) {
			if (($ps_row['verdict'] ?? '') !== 'signed' && empty($ps_row['style'])) { $ps_bad = true; }
		}
		echo '<div class="card mb-3"><div class="card-header"><strong>Package signatures</strong></div><div class="card-body">'
			. '<div class="mb-2 ' . ($ps_bad ? 'text-warning' : '') . '">' . htmlspecialchars((string)($result_data['verdict'] ?? '')) . '</div>'
			. '<table class="table table-sm mb-2"><thead><tr><th>Package</th><th>Kind</th><th>The site\'s check says</th></tr></thead><tbody>'
			. '<tr><td>Joinery</td><td>core</td><td>' . htmlspecialchars($ps_word(array('verdict' => $ps_core))) . '</td></tr>';
		foreach ($ps_packages as $ps_row) {
			echo '<tr><td><code>' . htmlspecialchars((string)($ps_row['name'] ?? '')) . '</code></td><td>' . htmlspecialchars((string)($ps_row['kind'] ?? ''))
				. '</td><td>' . htmlspecialchars($ps_word($ps_row)) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ((int)($result_data['more'] ?? 0) > 0) {
			echo '<p class="small text-muted mb-2">' . (int)$result_data['more'] . ' more named package(s) were left out of the list; what is not signed is listed first.</p>';
		}
		$ps_unnamed = is_array($result_data['unnamed'] ?? null) ? $result_data['unnamed'] : array();
		if ($ps_unnamed) {
			echo '<p class="mb-1 text-muted small">In the plugin and theme folders, and not known to the site as a package (counted, never named)</p><table class="table table-sm mb-2"><tbody>';
			foreach ($ps_unnamed as $ps_kind => $ps_by) {
				foreach ((is_array($ps_by) ? $ps_by : array()) as $ps_v => $ps_n) {
					echo '<tr><td>' . (int)$ps_n . ' in the ' . htmlspecialchars((string)$ps_kind) . ' folder</td><td>' . htmlspecialchars($ps_says[$ps_v] ?? 'unknown') . '</td></tr>';
				}
			}
			echo '</tbody></table>';
		}
		if ((int)($result_data['dropped'] ?? 0) > 0) {
			echo '<p class="small text-muted mb-0">' . (int)$result_data['dropped'] . ' row(s) the node sent were not in the shape this page keeps, and were dropped.</p>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'vault_unlocker_counts' && !empty($result_data['read'])) {
		// Counts only (agent 1.150.4): every value was held to a whole number.
		$vc = function ($v) { return $v === null ? '—' : number_format((int)$v); };
		$vv = $result_data['vaults'] ?? array();
		$vr = $result_data['unlock_rows'] ?? array();
		$vc_bad = (int)($result_data['passphrase_root_with_content'] ?? 0) > 0 || (int)($result_data['retired_passphrase_unscrubbed'] ?? 0) > 0;
		echo '<div class="card mb-3"><div class="card-header"><strong>Vault counts</strong></div><div class="card-body">'
			. '<div class="mb-2 ' . ($vc_bad ? 'text-warning' : '') . '">' . htmlspecialchars((string)($result_data['verdict'] ?? '')) . '</div>'
			. '<table class="table table-sm mb-2"><tbody>'
			. '<tr><th>Accounts with a vault</th><td>' . $vc($vv['accounts'] ?? null) . '</td></tr>'
			. '<tr><th>Account vaults (the server can open)</th><td>' . $vc($vv['account'] ?? null) . '</td></tr>'
			. '<tr><th>Root vaults (held in the browser)</th><td>' . $vc($vv['root'] ?? null) . '</td></tr>'
			. '<tr><th>Content vaults</th><td>' . $vc($vv['content'] ?? null) . ' across ' . $vc($vv['content_scopes'] ?? null) . ' kind(s) of content</td></tr>'
			. '<tr><th>Accounts with content under a root a passphrase opens</th><td>' . $vc($result_data['passphrase_root_with_content'] ?? null) . '</td></tr>'
			. '<tr><th>Removed passphrases still holding a wrapped secret</th><td>' . $vc($result_data['retired_passphrase_unscrubbed'] ?? null) . '</td></tr>'
			. '</tbody></table>'
			. '<table class="table table-sm mb-0"><thead><tr><th>Unlock method</th><th>In use</th><th>Removed</th></tr></thead><tbody>';
		foreach (array('passkey' => 'Passkey', 'recovery' => 'Recovery code', 'passphrase' => 'Passphrase', 'root' => 'Content key under the root') as $vt => $vlabel) {
			echo '<tr><td>' . $vlabel . '</td><td>' . $vc($vr[$vt]['live'] ?? null)
				. ($vt === 'recovery' ? ' <span class="text-muted">(' . $vc($vr['recovery']['live_used'] ?? null) . ' already used)</span>' : '')
				. '</td><td>' . $vc($vr[$vt]['retired'] ?? null) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ((int)($vr['other'] ?? 0) > 0 || (int)($vr['reserved'] ?? 0) > 0 || (int)($vv['held_by_other'] ?? 0) > 0) {
			echo '<div class="small text-muted mt-2">' . $vc($vr['other'] ?? null) . ' row(s) of a type the site does not write, '
				. $vc($vr['reserved'] ?? null) . ' left unfinished by a request, ' . $vc($vv['held_by_other'] ?? null) . ' vault(s) with an unknown key holder.</div>';
		}
		echo '</div></div>';
	} elseif (is_array($result_data) && $job_type === 'schema_probe' && !empty($result_data['read'])) {
		$table = htmlspecialchars((string)($result_data['table'] ?? ''));
		echo '<div class="card mb-3"><div class="card-header"><strong>' . $table . '</strong> <small class="text-muted">— ';
		if (empty($result_data['exists'])) {
			echo 'does not exist in the site\'s schema</small></div></div>';
		} else {
			$n = (int)($result_data['row_count'] ?? -1);
			echo ($n < 0 ? 'row count unknown' : number_format($n) . ' row(s)' . (empty($result_data['row_count_exact']) ? ' (planner estimate; too large to count in time)' : ''))
				. '</small></div>';
			echo '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Column</th><th>Type</th><th>Nullable</th><th>Default</th></tr></thead><tbody>';
			foreach ((array)($result_data['columns'] ?? array()) as $c) {
				echo '<tr><td>' . htmlspecialchars((string)($c['name'] ?? '')) . '</td><td>' . htmlspecialchars((string)($c['type'] ?? ''))
					. (isset($c['max_length']) ? '(' . (int)$c['max_length'] . ')' : '') . '</td><td>'
					. (!empty($c['nullable']) ? 'yes' : '<strong>NOT NULL</strong>') . '</td><td><small>'
					. htmlspecialchars((string)($c['default'] ?? '')) . '</small></td></tr>';
			}
			echo '</tbody></table></div>';
			$idx = (array)($result_data['indexes'] ?? array());
			if ($idx) {
				echo '<ul class="svm-list small">';
				foreach ($idx as $i) {
					echo '<li><strong>' . htmlspecialchars((string)($i['name'] ?? '')) . '</strong> '
						. htmlspecialchars((string)($i['definition'] ?? '')) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'page_probe' && !empty($result_data['read'])) {
		$h = function ($v) { return htmlspecialchars((string)$v); };
		$st = (int)$result_data['status'];
		$lm = $result_data['landmarks'];
		echo '<div class="card mb-3"><div class="card-header"><strong>' . $h($result_data['page']) . '</strong> <small class="'
			. ($st >= 200 && $st < 400 ? 'text-muted' : 'text-danger') . '">— as ' . $h($result_data['viewer']) . ', HTTP ' . $st
			. ', ' . number_format((int)$result_data['bytes']) . ' bytes'
			. ($result_data['render_ms'] !== null ? ', ' . (int)$result_data['render_ms'] . ' ms' : '')
			. ($result_data['statements'] !== null ? ', ' . (int)$result_data['statements'] . ' queries' : '')
			. ($result_data['peak_memory'] !== null ? ', ' . $h(JobResultProcessor::format_size((int)$result_data['peak_memory'])) . ' peak memory' : '')
			. '</small></div><div class="card-body">';
		echo '<div>Landmarks: header ' . ($lm['header'] ? 'yes' : '<strong>no</strong>') . ', main ' . ($lm['main'] ? 'yes' : '<strong>no</strong>')
			. ', footer ' . ($lm['footer'] ? 'yes' : '<strong>no</strong>') . '; ' . (int)$lm['forms'] . ' form(s)</div>';
		echo '<div class="small text-muted">Structure hash ' . $h(substr($result_data['structure_hash'], 0, 16)) . ' — the same page renders to the same hash while its structure is unchanged.</div>';
		if (!empty($result_data['error'])) {
			echo '<div class="text-danger small">The page was never rendered — ' . $h($result_data['error']) . '.</div>';
		} elseif (!$result_data['reported']) {
			echo '<div class="text-warning small">The render left no report (it may have died before its end); timing, queries and warnings are unknown.</div>';
		}
		if ($result_data['warnings']) {
			echo '<div class="mt-2"><strong>PHP warnings and errors</strong></div><ul class="small mb-1">';
			foreach ($result_data['warnings'] as $w) { echo '<li>' . $h($w['type']) . ' at ' . $h($w['at']) . '</li>'; }
			echo '</ul>';
		}
		if ($result_data['failed_assets']) {
			echo '<div class="mt-2"><strong>Assets that failed to load</strong></div><ul class="small mb-1">';
			foreach ($result_data['failed_assets'] as $a) { echo '<li>' . $h($a['path']) . ' — HTTP ' . (int)$a['status'] . '</li>'; }
			echo '</ul>';
		}
		if (!empty($result_data['failed_assets_unnamed'])) {
			echo '<div class="small text-muted">' . (int)$result_data['failed_assets_unnamed']
				. ' more asset path(s) failed that the release does not ship; they may come from what members wrote, so they are counted, not named.</div>';
		}
		if (!empty($result_data['truncated'])) {
			echo '<div class="small text-muted">The page was larger than 4 MiB; its structure was read from the first 4 MiB.</div>';
		}
		foreach ($result_data['warnings'] as $w) {
			if ($w['type'] === 'refused_write') {
				echo '<div class="small text-danger">The render tried to write (at ' . $h($w['at']) . '); the probe session is view-only and refused it.</div>';
				break;
			}
		}
		if ($result_data['cleanup'] !== 'done') {
			echo '<div class="text-danger small">Cleanup: ' . $h($result_data['cleanup']) . '</div>';
		}
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'largest_files' && !empty($result_data['read'])) {
		$fmt = function ($v) { return is_int($v) ? JobResultProcessor::format_size($v) : 'unknown'; };
		$root_paths = array();
		foreach ((is_array($result_data['roots'] ?? null) ? $result_data['roots'] : array()) as $r) {
			$root_paths[(string)$r['label']] = (string)$r['path'];
		}
		$files = is_array($result_data['files'] ?? null) ? $result_data['files'] : array();
		$shown_bytes = 0;
		foreach ($files as $f) { $shown_bytes += (int)$f['bytes']; }
		echo '<div class="card mb-3"><div class="card-header"><strong>Biggest files</strong> <small class="text-muted">— '
			. count($files) . ' shown, ' . htmlspecialchars($fmt($shown_bytes)) . ' between them, of '
			. htmlspecialchars(is_int($result_data['files_total'] ?? null) ? number_format($result_data['files_total']) : 'unknown')
			. ' files (' . htmlspecialchars($fmt($result_data['bytes_total'] ?? null)) . ')'
			. (!empty($result_data['partial']) ? ' — the walk could not read everything, so the list may be short' : '')
			. '</small></div><div class="card-body">';
		if (!$files) {
			echo '<p class="mb-0 text-muted">No file of a megabyte or more.</p>';
		} else {
			echo '<table class="table table-sm mb-2"><thead><tr><th>File</th><th>Where</th><th class="text-end">Size</th><th>Changed</th></tr></thead><tbody>';
			foreach ($files as $f) {
				echo '<tr><td class="svm-break">' . htmlspecialchars((string)$f['path']) . '</td>'
					. '<td><small class="text-muted">' . htmlspecialchars($f['root'] === 'data' ? 'data root' : 'site tree') . '</small></td>'
					. '<td class="text-end">' . htmlspecialchars($fmt($f['bytes'])) . '</td>'
					. '<td><small>' . htmlspecialchars((string)$f['modified']) . '</small></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="mb-0 text-muted small">Paths are relative to the site tree (' . htmlspecialchars($root_paths['site'] ?? 'unknown')
			. ')' . (isset($root_paths['data']) ? ' or the site\'s data-root folder (' . htmlspecialchars($root_paths['data']) . ')' : '')
			. '. Names are redacted on the node: a run of asterisks stands for an address or a token.</p>';
		echo '</div></div>';
		$result_data = null;
	} elseif (is_array($result_data) && $job_type === 'disk_usage' && !empty($result_data['read'])) {
		$fmt = function ($v) {
			if ($v === 'absent') { return 'not present'; }
			return is_int($v) ? JobResultProcessor::format_size($v) : 'unknown';
		};
		$tree = is_array($result_data['tree'] ?? null) ? $result_data['tree'] : array();
		$fs   = is_array($result_data['filesystem'] ?? null) ? $result_data['filesystem'] : array();
		echo '<div class="card mb-3"><div class="card-header"><strong>Disk usage</strong> <small class="text-muted">— '
			. htmlspecialchars($fmt($fs['used_bytes'] ?? null)) . ' used of '
			. htmlspecialchars($fmt($fs['total_bytes'] ?? null)) . ', '
			. htmlspecialchars($fmt($fs['avail_bytes'] ?? null)) . ' free'
			. (!empty($tree['partial']) ? ' — the walk could not read everything, so the tree figures are a floor' : '')
			. '</small></div><div class="card-body">';
		echo '<p class="mb-1"><strong>' . htmlspecialchars((string)($tree['path'] ?? '')) . '</strong>: '
			. htmlspecialchars($fmt($tree['total_bytes'] ?? null)) . '</p>';
		$rows = function ($entries) use ($fmt) {
			echo '<table class="table table-sm mb-3"><tbody>';
			foreach ((is_array($entries) ? $entries : array()) as $e) {
				echo '<tr><td>' . htmlspecialchars((string)($e['path'] ?? '')) . '</td>'
					. '<td class="text-end">' . htmlspecialchars($fmt($e['bytes'] ?? null)) . '</td></tr>';
			}
			echo '</tbody></table>';
		};
		// Depth two, so a parent and a child both appear: the pair is the
		// answer to "which part of it", not a double count.
		$rows($tree['entries'] ?? array());
		$dr = is_array($result_data['data_root'] ?? null) ? $result_data['data_root'] : null;
		if ($dr) {
			$dr_fs = is_array($dr['filesystem'] ?? null) ? $dr['filesystem'] : array();
			$dr_tree = is_array($dr['tree'] ?? null) ? $dr['tree'] : array();
			echo '<p class="mb-1"><strong>' . htmlspecialchars((string)($dr_fs['path'] ?? '')) . '</strong> (the data root): '
				. htmlspecialchars($fmt($dr_fs['used_bytes'] ?? null)) . ' used of '
				. htmlspecialchars($fmt($dr_fs['total_bytes'] ?? null)) . ', '
				. htmlspecialchars($fmt($dr_fs['avail_bytes'] ?? null)) . ' free'
				. (!empty($dr_tree['partial']) ? ' <small class="text-muted">(the walk could not read everything, so these are a floor)</small>' : '')
				. '</p>';
			// A file-backed data root's image is set aside whole, so /srv
			// below reads as its full size however little is used inside.
			$dr_image = is_array($dr['image'] ?? null) ? $dr['image'] : null;
			if ($dr_image && is_int($dr_image['allocated_bytes'] ?? null)) {
				echo '<p class="mb-1 text-muted small">' . htmlspecialchars($fmt($dr_image['allocated_bytes']))
					. ' is set aside on the main disk for the data root (<code>' . htmlspecialchars((string)$dr_image['path'])
					. '</code>), and ' . htmlspecialchars($fmt($dr_fs['used_bytes'] ?? null))
					. ' of that is used. <code>/srv</code> below counts the whole file.</p>';
			}
			$rows($dr_tree['entries'] ?? array());
		}
		echo '<p class="mb-1 text-muted small">Machine directories</p>';
		$machine_rows = is_array($result_data['machine'] ?? null) ? $result_data['machine'] : array();
		// What /var/lib holds outside the folders named above it: one figure,
		// since a folder there can be named for software the owner installed.
		if (is_int($result_data['var_lib_other_bytes'] ?? null)) {
			$with_other = array();
			foreach ($machine_rows as $e) {
				$with_other[] = $e;
				if (($e['path'] ?? '') === '/var/lib') {
					$with_other[] = array('path' => '/var/lib, everything not named here', 'bytes' => $result_data['var_lib_other_bytes']);
				}
			}
			$machine_rows = $with_other;
		}
		$rows($machine_rows);
		echo '</div></div>';
		$result_data = null;
	}
	if ($result_data) {
		echo '<div class="card mb-3"><div class="card-header"><strong>Structured Result</strong></div><div class="card-body">';
		echo '<pre>' . htmlspecialchars(SmSecretRedactor::redact(json_encode($result_data, JSON_PRETTY_PRINT))) . '</pre>';
		echo '</div></div>';
	}
}

// Show steps
$commands = $job->get('mjb_commands');
$commands_data = is_string($commands) ? json_decode($commands, true) : $commands;
if ($commands_data && isset($commands_data['steps'])) {
	echo '<div class="card mb-3"><div class="card-header"><strong>Steps</strong> <small class="text-muted">— progress indicator for job execution</small></div>';
	echo '<ul class="svm-list">';
	// mjb_current_step is the 0-based index of the running (or last-run) step.
	$raw_current = intval($job->get('mjb_current_step'));
	$status = $job->get('mjb_status');
	// (status-icon styling moved to .svm-status-icon)
	foreach ($commands_data['steps'] as $i => $step) {
		if ($status === 'completed') {
			$icon = '<span class="text-success me-2 svm-status-icon">&#10003;</span>';
		} elseif ($i < $raw_current) {
			$icon = '<span class="text-success me-2 svm-status-icon">&#10003;</span>';
		} elseif ($i === $raw_current) {
			if ($status === 'failed') {
				$icon = '<span class="text-danger me-2 svm-status-icon">&#10007;</span>';
			} elseif ($status === 'running') {
				$icon = '<span class="text-primary me-2 svm-status-icon">&#9654;</span>';
			} elseif ($status === 'cancelled') {
				$icon = '<span class="text-muted me-2 svm-status-icon">&#9633;</span>';
			} else {
				$icon = '<span class="text-muted me-2 svm-status-icon">&#9675;</span>';
			}
		} else {
			$icon = '<span class="text-muted me-2 svm-status-icon">&#9675;</span>';
		}
		echo '<li>' . $icon . htmlspecialchars($step['label']) . ' <small class="text-muted">(' . htmlspecialchars($step['type']) . ')</small></li>';
	}
	echo '</ul></div>';
}
?>

<?php if (in_array($job->get('mjb_status'), ['queued', 'pending', 'running'])): ?>
<?php echo SmAssets::script_tag(); ?>
<?php echo PageScript::json('job-detail-config', array(
	'job_id' => (int)$job->key,
	'status' => (string)$job->get('mjb_status'),
	'offset' => strlen(SmSecretRedactor::redact($job->transcript() ?: '')),
)), PageScript::src('plugins/server_manager/assets/js/job-detail.js'); ?>
<?php endif; ?>

<?php
$page->admin_footer();
?>
