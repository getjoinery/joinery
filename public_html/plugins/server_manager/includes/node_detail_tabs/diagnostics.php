<?php
/**
 * node_detail — Diagnostics tab partial.
 *
 * The questions a person asks of a node when something is wrong: how its
 * install went, whether the site or the path to it is slow, its logs, and
 * the diagnose-and-repair forms. Each answer is a job; its result is on the
 * job page.
 *
 * Included by views/admin/node_detail.php in the shell's scope; the shell
 * owns node loading, the tab whitelist, and the permission gate.
 *
 * In scope: $node, $page, $session, $base_url, $may_change.
 *
 * @version 1.21 - its buttons name only classes the page has rules for
 * @version 1.20 - Busiest programs: what is using the machine's processor and memory, and what its kernel killed for
 *                 memory (top_processes, agent 1.153.0)
 * @version 1.19 - Diagnose and repair: Kernel module, whether one named module is loaded and what holds it (kernel_module, agent 1.152.0)
 * @version 1.18 - The machine: Package signatures, what the site's signature check says of each plugin and theme (package_signatures, agent 1.150.11)
 * @version 1.17 - The machine: Vault counts, how the site's vaults are opened, as counts (vault_unlocker_counts)
 * @version 1.16 - The machine: Validations, the site's settings checks (site_validations, agent 1.150.2)
 * @version 1.15 - the converger journal form reads an earlier part of the last week, or counts a marker (unit_journal window, agent 1.149.4)
 * @version 1.14 - Logs: the log table form offers the outbox and a window of the last week (agent 1.139.0)
 * @version 1.13 - Logs: Mail received (24 h / 7 days), what the site's Postfix did with its mail (mail_log_summary, agent 1.136.0)
 * @version 1.12 - The machine: Anyone busy (quiet_check), what the Reboot When Quiet task asks before a reboot
 * @version 1.11 - Logs: the error table among the log tables, and Script policy refusals (7 days) (agent 1.127.0)
 * @version 1.10 - The machine: Mailbox (mailbox_status), the spam-learning counts and the site's mail domains
 * @version 1.9 - Compare edge and direct is data-jy-busy (no inline handler)
 * @version 1.8 - Vault windows (24 h): the vault's unlock history through log_table_tail (agent 1.113.0)
 * @version 1.7 - Old key census removed with the v1 code
 * @version 1.6 - The machine: Old key census (v1_census, agent 1.103.0; TEMPORARY, removed with the v1 code)
 * @version 1.5 - Site containers: Read site converger in its own box, offered whatever this machine's log switch
 *                says, because the site's own switch decides (agent 1.102.0); Logs: a machine with no site picks
 *                the site container for a per-site configuration file
 * @version 1.4 - The machine: Mail relay (relay_status, agent 1.101.0), where the Mailbox plugin is on
 * @version 1.3 - The machine: Biggest files (largest_files, agent 1.100.0), offered where the owner allows log access
 * @version 1.2 - Logs: Read site converger, for one of the machine's site containers (site_converger, agent 1.98.0)
 * @version 1.1 - Logs: the host converger's journal (unit_journal joinery-host-converger, agent 1.97.0), the
 *                record of which installer failed a converge on a host with a data root
 * @version 1.0 - Reports, the machine's questions, Logs, Diagnose and repair
 */
?>
<form id="nodeActionInstallReport" method="post" action="<?php echo $base_url; ?>" hidden>
<input type="hidden" name="action" value="install_report">
<?php echo SmAdminCsrf::field(); ?>
</form>
<form id="nodeActionEdgeOrigin" method="post" action="<?php echo $base_url; ?>" hidden>
<input type="hidden" name="action" value="edge_vs_origin">
<?php echo SmAdminCsrf::field(); ?>
</form>
<?php foreach (['nodeActionDiskUsage' => 'disk_usage', 'nodeActionLargestFiles' => 'largest_files', 'nodeActionListeningSockets' => 'listening_sockets',
	'nodeActionContainerInventory' => 'container_inventory', 'nodeActionSpamLearning' => 'mailbox_status', 'nodeActionRelayStatus' => 'relay_status',
	'nodeActionSiteStateReport' => 'site_state_report', 'nodeActionNetHealth' => 'net_health',
	'nodeActionWebWorkers' => 'web_workers', 'nodeActionTopProcesses' => 'top_processes', 'nodeActionVaultCounts' => 'vault_unlocker_counts', 'nodeActionPackageSignatures' => 'package_signatures', 'nodeActionQuietCheck' => 'quiet_check', 'nodeActionSiteValidations' => 'site_validations'] as $form_id => $form_action) { ?>
<form id="<?php echo $form_id; ?>" method="post" action="<?php echo $base_url; ?>" hidden>
	<input type="hidden" name="action" value="<?php echo $form_action; ?>">
	<?php echo SmAdminCsrf::field(); ?>
</form>
<?php } ?>
<?php
$shown = 0;
$tools_buttons = array();
// The install log has only ever been readable by a shell on the box. A
// node whose agent can read it offers the report; one that cannot
// shows nothing rather than a button that would refuse.
if (JobCommandBuilder::has_primitive($node, 'install_report')) {
	$tools_buttons['install'] = '<button type="submit" form="nodeActionInstallReport" class="btn btn-sm btn-outline-secondary py-0 svm-fs-075" title="How the first-boot install went: DNS, certificate, and the tail of the install log">Install Report</button>';
}
// Is the site slow, or the path to it? The same requests timed through the
// site's public name and straight at the machine, side by side, from here
// (EdgeOriginProbe). Takes up to a minute; no agent involved.
if (EdgeOriginProbe::site($node) && EdgeOriginProbe::origins($node)) {
	// Disabled on the first click: a run takes up to a minute, and a second
	// click would start a second run beside it.
	$tools_buttons['edge'] = '<button type="submit" form="nodeActionEdgeOrigin" data-jy-busy="Comparing…" class="btn btn-sm btn-outline-secondary py-0 svm-fs-075" title="Time the same requests through the site\'s public name (its edge, such as Cloudflare) and straight at this machine, side by side, and say which one stalls. Takes up to a minute.">Compare edge and direct</button>';
}

if ($tools_buttons) {
	$page->begin_box(['title' => 'Reports']);
	echo '<div class="d-flex flex-wrap gap-1">' . implode(' ', $tools_buttons) . '</div>';
	$tools_notes = array();
	if (isset($tools_buttons['install'])) {
		$tools_notes[] = 'Install Report: how the first-boot install went (DNS, certificate, the end of the install log).';
	}
	if (isset($tools_buttons['edge'])) {
		$tools_notes[] = 'Compare edge and direct: the same requests through the site\'s public name and straight at this machine, to tell a slow site from a slow path to it.';
	}
	echo '<div class="small text-muted mt-2">' . implode(' ', $tools_notes) . '</div>';
	$page->end_box();
	$shown++;
}

// The machine's questions, each a button with what it answers beside it.
$diag_hr = json_decode((string)$node->get('mgn_last_host_report'), true);
$diag_hr = is_array($diag_hr) ? JobResultProcessor::sanitise_host_report($diag_hr) : null;
$diag_status = json_decode((string)$node->get('mgn_last_status_data'), true);
$diag_on_container = trim((string)$node->get('mgn_container_name')) !== '';
$machine_qs = array();
if (JobCommandBuilder::has_primitive($node, 'disk_usage')) {
	$machine_qs[] = array('nodeActionDiskUsage', 'What is using the disk?', 'The biggest directories in the site tree and the usual machine directories, sizes only.');
}
// Names files, so it sits behind the owner's log switch; where that is off
// the Logs box already says why, and the button is not offered.
if (JobCommandBuilder::has_primitive($node, 'largest_files') && JobCommandBuilder::log_access_refusal($node) === null) {
	$machine_qs[] = array('nodeActionLargestFiles', 'Biggest files', 'The site\'s twenty-five biggest files, by name, with their sizes and when each last changed. The site\'s settings folder is never looked at.');
}
if (JobCommandBuilder::has_primitive($node, 'listening_sockets')) {
	$machine_qs[] = array('nodeActionListeningSockets', 'Listening ports', 'The addresses and ports the machine listens on, with the program and unit holding each.');
}
// Network health is the host's: a site container's own network is not
// where its edge connects.
if (JobCommandBuilder::has_primitive($node, 'net_health') && !$diag_on_container) {
	$machine_qs[] = array('nodeActionNetHealth', 'Network', 'Whether the machine is dropping packets or connections: kernel counters read twice ten seconds apart, the connection table, the web listeners\' queues. Takes about fifteen seconds.');
}
if (JobCommandBuilder::has_primitive($node, 'top_processes')) {
	$machine_qs[] = array('nodeActionTopProcesses', 'Busiest programs', 'What is using the processor and memory right now, by program name and systemd unit, and what the kernel killed for memory in the last week. No command line is read. Takes about five seconds.');
}
if (JobCommandBuilder::has_primitive($node, 'web_workers')) {
	$machine_qs[] = array('nodeActionWebWorkers', 'Web workers', 'Whether Apache and PHP have free workers now, and how often PHP ran out in the last day.');
}
if (JobCommandBuilder::has_primitive($node, 'vault_unlocker_counts') && $node->hosts_site()) {
	$machine_qs[] = array('nodeActionVaultCounts', 'Vault counts', 'How the site\'s encryption vaults are opened, as counts: vaults by kind, unlock methods by type, accounts whose vault a passphrase still opens, and removed passphrases not yet wiped. No account is named.');
}
if (JobCommandBuilder::has_primitive($node, 'package_signatures') && $node->hosts_site()) {
	$machine_qs[] = array('nodeActionPackageSignatures', 'Package signatures', 'What the site\'s own signature check says of its core and of each plugin and theme: signed, unsigned, signed by a key the site does not trust, or changed since signing. A folder the site does not know as a package is counted, not named. No key or file is named. Asked at most once in ten minutes: a second press shows the last answer.');
}
if (JobCommandBuilder::has_primitive($node, 'quiet_check')) {
	$machine_qs[] = array('nodeActionQuietCheck', 'Anyone busy', 'Whether anyone is using the machine or its site now: logins, signed-in visitors, forms sent, installs, backups, long queries, mail sent. What the automatic reboot asks first; counts only.');
}
// The site's own settings checks, as its Run All Validations buttons run
// them; asked at most once in ten minutes (a second press shows the last).
if (JobCommandBuilder::has_primitive($node, 'site_validations')) {
	$machine_qs[] = array('nodeActionSiteValidations', 'Validations', 'Whether the site\'s payment keys open and its Stripe webhook endpoints carry the events it needs, live and test; its mail services and domain records; Composer; and whether a hosted order can be fulfilled. A status and a reason word per check, never a key, account or domain.');
}
if (JobCommandBuilder::has_primitive($node, 'site_state_report')) {
	$machine_qs[] = array('nodeActionSiteStateReport', 'Site state records', 'What the machine records about its sites being quiet or copies: each record\'s name, size and time.');
}
if (JobCommandBuilder::has_primitive($node, 'container_inventory') && is_array($diag_hr['containers'] ?? null)) {
	$machine_qs[] = array('nodeActionContainerInventory', 'All containers', 'Every container on this machine: whether install.sh made it, its image, mounts and run spec.');
}
// Whether members' spam corrections reach the filter: counts only. Asked of
// a site whose Mailbox plugin is on.
$diag_mailbox = false;
foreach ((is_array($diag_status['plugins'] ?? null) ? $diag_status['plugins'] : array()) as $pl) {
	if (is_array($pl) && ($pl['name'] ?? '') === 'mailbox' && ($pl['active'] ?? null) === true) { $diag_mailbox = true; }
}
if ($diag_mailbox && (JobCommandBuilder::has_primitive($node, 'mailbox_status') || in_array('spam_learning_status', AgentVocabulary::reported_words($node), true))) {
	$machine_qs[] = array('nodeActionSpamLearning', 'Mailbox', 'Whether what members mark as spam or not spam reaches the spam filter (counts only), and the site\'s mail domains, each of which can then be checked: its Setup rows, send protection and DNS as this machine sees it.');
}
if ($diag_mailbox && JobCommandBuilder::has_primitive($node, 'relay_status')) {
	$machine_qs[] = array('nodeActionRelayStatus', 'Mail relay', 'This site\'s view of its mail relay: the version and health it last reported, the map push, pickup and held mail, the transport key\'s kind, and mail arriving. No addresses.');
}
if ($machine_qs) {
	$page->begin_box(['title' => 'The machine']);
	echo '<table class="table table-sm mb-0 align-middle"><tbody>';
	foreach ($machine_qs as list($form_id, $label, $what)) {
		echo '<tr><td style="white-space:nowrap"><button type="submit" form="' . $form_id . '" class="btn btn-sm btn-outline-secondary py-0 svm-fs-075">'
			. htmlspecialchars($label) . '</button></td><td class="small text-muted">' . htmlspecialchars($what) . '</td></tr>';
	}
	echo '</tbody></table>';
	$page->end_box();
	$shown++;
}

// The machine's site containers, from its last host report: the Logs box's
// per-site configuration files and the Site containers box name one of them.
$sc_sites = array();
foreach ((is_array($diag_hr['containers'] ?? null) ? $diag_hr['containers'] : array()) as $sc_c) {
	$sc_name = is_array($sc_c) ? (string)($sc_c['name'] ?? '') : '';
	if (preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $sc_name)) { $sc_sites[$sc_name] = $sc_name; }
}

// The site's own logs, read on the node and redacted there, for a node
// whose agent ships the two log words. The owner's switch on the node
// decides; the node reports it at every poll, so a node that has said
// "off" gets the reason here instead of a job that would be refused.
$has_site_log  = JobCommandBuilder::has_primitive($node, 'site_log');
$has_log_table = JobCommandBuilder::has_primitive($node, 'log_table_tail');
$has_file_head = JobCommandBuilder::has_primitive($node, 'file_head');
$has_log_count = JobCommandBuilder::has_primitive($node, 'site_log_count');
if ($has_site_log || $has_log_table || $has_file_head || $has_log_count) {
	$log_refusal = JobCommandBuilder::log_access_refusal($node);
	$page->begin_box(['title' => 'Logs']);
	if ($log_refusal !== null) {
		echo '<div class="small text-muted">' . htmlspecialchars($log_refusal) . '</div>';
	} else {
		echo '<div class="small text-muted mb-2">The last lines of one of the site\'s log files, or the newest rows of one of its log tables. '
			. 'The node masks credentials and personal data before anything is sent; the result is on the job page.</div>';
		echo '<div class="d-flex flex-wrap gap-4">';
		if ($has_site_log) {
			echo '<div>';
			$fw_log = $page->getFormWriter('site_log_form', [
				'action' => $base_url . '&tab=diagnostics',
				'values' => ['file' => 'error', 'lines' => '100'],
			]);
			$fw_log->begin_form();
			$fw_log->hiddeninput('action', '', ['id' => 'site_log_action', 'value' => 'site_log']);
			$fw_log->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'site_log_csrf', 'value' => SmAdminCsrf::token()]);
			// What this node's own agent will answer about: the PostgreSQL
			// entry is newer than the word, so an older agent does not
			// offer it and the picker does not either.
			$fw_log->dropinput('file', 'Log file', ['options' => JobCommandBuilder::site_log_files_for($node)]);
			$fw_log->checkboxinput('previous', 'Previous rotation (yesterday\'s file)');
			$fw_log->numberinput('lines', 'Lines (1 to ' . JobCommandBuilder::LOG_MAX_COUNT . ')', ['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_COUNT]);
			$fw_log->submitbutton('btn_site_log', 'Read log file', ['class' => 'btn btn-sm btn-outline-secondary']);
			$fw_log->end_form();
			echo '</div>';
		}
		// A question about a window (did this appear since the upgrade?) is
		// answered by counting, not by the last lines: on a busy site those
		// stop short of the window, and the count says when it did.
		if ($has_log_count) {
			echo '<div>';
			$fw_cnt = $page->getFormWriter('site_log_count_form', [
				'action' => $base_url . '&tab=diagnostics',
				'values' => ['since' => gmdate('Y-m-d H:i', time() - 3600)],
			]);
			$fw_cnt->begin_form();
			$fw_cnt->hiddeninput('action', '', ['id' => 'site_log_count_action', 'value' => 'site_log_count']);
			$fw_cnt->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'site_log_count_csrf', 'value' => SmAdminCsrf::token()]);
			$fw_cnt->textinput('since', 'Problem lines in the error log since (UTC, YYYY-MM-DD HH:MM)');
			$fw_cnt->submitbutton('btn_site_log_count', 'Count problem lines', ['class' => 'btn btn-sm btn-outline-secondary']);
			$fw_cnt->end_form();
			echo '</div>';
		}
		if ($has_log_table) {
			echo '<div>';
			$fw_tbl = $page->getFormWriter('log_table_form', [
				'action' => $base_url . '&tab=diagnostics',
				'values' => ['table' => 'logins', 'rows' => '50'],
			]);
			$fw_tbl->begin_form();
			$fw_tbl->hiddeninput('action', '', ['id' => 'log_table_action', 'value' => 'log_table_tail']);
			$fw_tbl->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'log_table_csrf', 'value' => SmAdminCsrf::token()]);
			$fw_tbl->dropinput('table', 'Log table', ['options' => JobCommandBuilder::log_tables_for($node)]);
			$fw_tbl->numberinput('rows', 'Rows (1 to ' . JobCommandBuilder::LOG_MAX_COUNT . ')', ['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_COUNT]);
			// A window of the last week, for rows past the newest 200: an
			// agent from LOG_WINDOW_AGENT reads rows older than a given age.
			if (version_compare(AgentVocabulary::version($node) ?: '0', JobCommandBuilder::LOG_WINDOW_AGENT, '>=')) {
				$fw_tbl->numberinput('hours', 'Within the last hours (optional, 1 to ' . JobCommandBuilder::LOG_MAX_HOURS . ')', ['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_HOURS]);
				$fw_tbl->numberinput('older_than_hours', 'Older than hours (optional, 1 to ' . (JobCommandBuilder::LOG_MAX_HOURS - 1) . ')', ['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_HOURS - 1]);
			}
			$fw_tbl->submitbutton('btn_log_table', 'Read log table', ['class' => 'btn btn-sm btn-outline-secondary']);
			$fw_tbl->end_form();
			echo '</div>';
			// What visitors' browsers said the strict script policy refused on
			// this site: the rows CspReport wrote to its error table.
			if (version_compare(AgentVocabulary::version($node) ?: '0', JobCommandBuilder::LOG_ERRORS_AGENT, '>=')) {
				echo '<div>';
				$fw_sp = $page->getFormWriter('script_policy_form', ['action' => $base_url . '&tab=diagnostics']);
				$fw_sp->begin_form();
				$fw_sp->hiddeninput('action', '', ['id' => 'script_policy_action', 'value' => 'log_table_tail']);
				$fw_sp->hiddeninput('table', '', ['id' => 'script_policy_table', 'value' => 'errors']);
				$fw_sp->hiddeninput('kind', '', ['id' => 'script_policy_kind', 'value' => 'script_policy']);
				$fw_sp->hiddeninput('hours', '', ['id' => 'script_policy_hours', 'value' => (string)JobCommandBuilder::LOG_MAX_HOURS]);
				$fw_sp->hiddeninput('rows', '', ['id' => 'script_policy_rows', 'value' => (string)JobCommandBuilder::LOG_MAX_COUNT]);
				$fw_sp->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'script_policy_csrf', 'value' => SmAdminCsrf::token()]);
				$fw_sp->submitbutton('btn_script_policy', 'Script policy refusals (7 days)', ['class' => 'btn btn-sm btn-outline-secondary',
					'helptext' => 'What visitors\' browsers reported the strict script policy refused on this site in the last week: the page, what was refused and when. A script a browser extension added shows here too.']);
				$fw_sp->end_form();
				echo '</div>';
			}
			// The vault's unlock history: each window paired with its close,
			// where its key was held, why it ended (agent_event_log_filter.md).
			if (version_compare(AgentVocabulary::version($node) ?: '0', JobCommandBuilder::LOG_FILTER_AGENT, '>=')) {
				echo '<div>';
				$fw_vw = $page->getFormWriter('vault_windows_form', ['action' => $base_url . '&tab=diagnostics']);
				$fw_vw->begin_form();
				$fw_vw->hiddeninput('action', '', ['id' => 'vault_windows_action', 'value' => 'log_table_tail']);
				$fw_vw->hiddeninput('table', '', ['id' => 'vault_windows_table', 'value' => 'events']);
				$fw_vw->hiddeninput('event', '', ['id' => 'vault_windows_event', 'value' => 'vault_windows']);
				$fw_vw->hiddeninput('hours', '', ['id' => 'vault_windows_hours', 'value' => '24']);
				$fw_vw->hiddeninput('rows', '', ['id' => 'vault_windows_rows', 'value' => (string)JobCommandBuilder::LOG_EVENT_MAX_COUNT]);
				$fw_vw->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'vault_windows_csrf', 'value' => SmAdminCsrf::token()]);
				$fw_vw->submitbutton('btn_vault_windows', 'Vault windows (24 h)', ['class' => 'btn btn-sm btn-outline-secondary',
					'helptext' => 'Each vault unlock on this site in the last day: whether its key was held in the unseal daemon or the PHP pool, how it opened, and why and when it ended.']);
				$fw_vw->end_form();
				echo '</div>';
			}
		}
		// What the site's own Postfix did with its mail: compiled counts and
		// the newest outcomes' domains, never an address (mail_log_summary).
		if ($diag_mailbox && JobCommandBuilder::has_primitive($node, 'mail_log_summary')) {
			echo '<div>';
			foreach (array(24 => 'Mail received (24 h)', 168 => 'Mail received (7 days)') as $mls_hours => $mls_label) {
				$fw_ml = $page->getFormWriter('mail_log_summary_form_' . $mls_hours, ['action' => $base_url . '&tab=diagnostics']);
				$fw_ml->begin_form();
				$fw_ml->hiddeninput('action', '', ['id' => 'mail_log_summary_action_' . $mls_hours, 'value' => 'mail_log_summary']);
				$fw_ml->hiddeninput('hours', '', ['id' => 'mail_log_summary_hours_' . $mls_hours, 'value' => (string)$mls_hours]);
				$fw_ml->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'mail_log_summary_csrf_' . $mls_hours, 'value' => SmAdminCsrf::token()]);
				$fw_ml->submitbutton('btn_mail_log_summary_' . $mls_hours, $mls_label, ['class' => 'btn btn-sm btn-outline-secondary',
					'helptext' => $mls_hours === 24 ? 'What this machine\'s mail server did with mail sent to the site: delivered, deferred or refused and why, and the newest 20 with their domains. Counts only, never an address.' : '']);
				$fw_ml->end_form();
			}
			echo '</div>';
		}
		// The converger's journal: on a host with a data root it is the only
		// record of which installer failed a run, and the converger exits 0
		// either way, so it never appears among the failed units.
		if (JobCommandBuilder::has_primitive($node, 'unit_journal')
				&& array_key_exists('joinery-host-converger', JobCommandBuilder::unit_journal_units_for($node))) {
			echo '<div>';
			$fw_hc = $page->getFormWriter('converger_journal_form', [
				'action' => $base_url . '&tab=diagnostics',
				'values' => ['lines' => '200'],
			]);
			$fw_hc->begin_form();
			$fw_hc->hiddeninput('action', '', ['id' => 'converger_journal_action', 'value' => 'unit_journal']);
			$fw_hc->hiddeninput('unit', '', ['id' => 'converger_journal_unit', 'value' => 'joinery-host-converger']);
			$fw_hc->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'converger_journal_csrf', 'value' => SmAdminCsrf::token()]);
			$fw_hc->numberinput('lines', 'Host converger: lines of its journal (1 to ' . JobCommandBuilder::LOG_MAX_COUNT . ')',
				['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_COUNT,
				 'helptext' => 'Which installer failed the last runs, and why: each run says which installers ran and which did not.']);
			// An earlier part of the journal, or one number over up to a
			// week: offered to an agent that takes them.
			if (version_compare(AgentVocabulary::version($node) ?: '0', JobCommandBuilder::UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION, '>=')) {
				$fw_hc->numberinput('ago_minutes', 'Ending how many minutes ago (blank for now)',
					['min' => 0, 'max' => JobCommandBuilder::UNIT_JOURNAL_MAX_AGO_MINUTES,
					 'helptext' => 'With a length below, reads the first lines of that part of the last week instead of the newest lines.']);
				$fw_hc->numberinput('window_minutes', 'How many minutes long (1 to ' . JobCommandBuilder::UNIT_JOURNAL_MAX_WINDOW_MINUTES . '; up to '
					. JobCommandBuilder::UNIT_JOURNAL_MAX_AGO_MINUTES . ' for a count)',
					['min' => 1, 'max' => JobCommandBuilder::UNIT_JOURNAL_MAX_AGO_MINUTES]);
				$fw_hc->dropinput('count', 'Count instead of reading', ['options' => array('' => 'Read the lines') + JobCommandBuilder::UNIT_JOURNAL_COUNT_MARKERS,
					'helptext' => 'A count answers one number and no lines.']);
			}
			$fw_hc->submitbutton('btn_converger_journal', 'Read converger journal', ['class' => 'btn btn-sm btn-outline-secondary']);
			$fw_hc->end_form();
			echo '</div>';
		}
		// Host configuration, from the compiled readable list: the node
		// returns a line whose key names a credential as the key alone,
		// and never reads a file that is itself a secret.
		if ($has_file_head) {
			echo '<div>';
			$fw_cfg = $page->getFormWriter('file_head_form', [
				'action' => $base_url . '&tab=diagnostics',
				'values' => ['file' => 'fail2ban_joinery_sshd', 'lines' => '200'],
			]);
			$fw_cfg->begin_form();
			$fw_cfg->hiddeninput('action', '', ['id' => 'file_head_action', 'value' => 'file_head']);
			$fw_cfg->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'file_head_csrf', 'value' => SmAdminCsrf::token()]);
			$fw_cfg->dropinput('file', 'Configuration file', ['options' => JobCommandBuilder::FILE_HEAD_FILES]);
			// A per-site file (its vhost, logrotate, cron) on a machine with
			// no site names one of its containers; the node refuses it without.
			if (JobCommandBuilder::machine_has_no_site($node) && count($sc_sites) > 0) {
				$fw_cfg->dropinput('site', 'Site container (for a per-site file)', ['options' => $sc_sites]);
			}
			$fw_cfg->numberinput('lines', 'Lines (1 to ' . JobCommandBuilder::FILE_HEAD_MAX_LINES . ')', ['min' => 1, 'max' => JobCommandBuilder::FILE_HEAD_MAX_LINES]);
			$fw_cfg->submitbutton('btn_file_head', 'Read configuration', ['class' => 'btn btn-sm btn-outline-secondary']);
			$fw_cfg->end_form();
			echo '</div>';
		}
		echo '</div>';
	}
	$page->end_box();
	$shown++;
}

// A site container's own converger, read from this machine: a site with
// no agent of its own has no other way to say its converger stopped. Its own
// box, outside Logs, because the site's own log-access switch decides, not
// this machine's: the machine asks the site, and a site whose owner said no
// comes back as that refusal on the job page.
if (JobCommandBuilder::has_primitive($node, 'site_converger') && count($sc_sites) > 0) {
	$page->begin_box(['title' => 'Site containers']);
	echo '<div class="small text-muted mb-2">Read here only when that site\'s owner allows log access. '
		. 'The machine masks credentials and personal data before anything is sent; the result is on the job page.</div>';
	echo '<div>';
	$fw_sc = $page->getFormWriter('site_converger_form', [
		'action' => $base_url . '&tab=diagnostics',
		'values' => ['site' => array_key_first($sc_sites), 'lines' => '100'],
	]);
	$fw_sc->begin_form();
	$fw_sc->hiddeninput('action', '', ['id' => 'site_converger_action', 'value' => 'site_converger']);
	$fw_sc->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'site_converger_csrf', 'value' => SmAdminCsrf::token()]);
	$fw_sc->dropinput('site', 'Site container', ['options' => $sc_sites]);
	$fw_sc->numberinput('lines', 'Lines of its converger log (1 to ' . JobCommandBuilder::LOG_MAX_COUNT . ')',
		['min' => 1, 'max' => JobCommandBuilder::LOG_MAX_COUNT,
		 'helptext' => 'Whether the site\'s converger is running: when it last ran, its cron entry and cron, its code check, and its log.']);
	$fw_sc->submitbutton('btn_site_converger', 'Read site converger', ['class' => 'btn btn-sm btn-outline-secondary']);
	$fw_sc->end_form();
	echo '</div>';
	$page->end_box();
	$shown++;
}

// Asking the node about its own database, and running one installer.
$has_schema_probe = JobCommandBuilder::has_primitive($node, 'schema_probe');
$has_run_installer = $may_change && JobCommandBuilder::has_primitive($node, 'run_installer');
$has_page_probe = JobCommandBuilder::has_primitive($node, 'page_probe');
$has_kernel_module = JobCommandBuilder::has_primitive($node, 'kernel_module');
$has_reclaim = $may_change && JobCommandBuilder::has_primitive($node, 'reclaim_managed_file');
// Lifting a ban: offered with the jails the node's last host report named.
$unban_jails = [];
if ($may_change && JobCommandBuilder::has_primitive($node, 'unban_address')) {
	$unban_report = json_decode((string)$node->get('mgn_last_host_report'), true);
	foreach ((is_array($unban_report) && is_array($unban_report['fail2ban_jails'] ?? null)) ? $unban_report['fail2ban_jails'] : [] as $unban_jail) {
		$unban_name = is_array($unban_jail) ? (string)($unban_jail['name'] ?? '') : '';
		if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/D', $unban_name)) {
			$unban_jails[$unban_name] = $unban_name . (is_int($unban_jail['banned'] ?? null) ? ' (' . $unban_jail['banned'] . ' banned)' : '');
		}
	}
}
$has_unban = (bool)$unban_jails;
if ($has_schema_probe || $has_run_installer || $has_page_probe || $has_reclaim || $has_unban || $has_kernel_module) {
	$page->begin_box(['title' => 'Diagnose and repair']);
	echo '<div class="d-flex flex-wrap gap-4">';
	if ($has_schema_probe) {
		echo '<div>';
		$fw_sp = $page->getFormWriter('schema_probe_form', ['action' => $base_url . '&tab=diagnostics']);
		$fw_sp->begin_form();
		$fw_sp->hiddeninput('action', '', ['id' => 'schema_probe_action', 'value' => 'schema_probe']);
		$fw_sp->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'schema_probe_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_sp->textinput('table', 'Table', ['placeholder' => 'usr_users', 'maxlength' => 63,
			'helptext' => 'Whether it exists, its columns and indexes, and its row count. No row is read.']);
		$fw_sp->submitbutton('btn_schema_probe', 'Describe table', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_sp->end_form();
		echo '</div>';
	}
	if ($has_kernel_module) {
		echo '<div>';
		$fw_km = $page->getFormWriter('kernel_module_form', ['action' => $base_url . '&tab=diagnostics']);
		$fw_km->begin_form();
		$fw_km->hiddeninput('action', '', ['id' => 'kernel_module_action', 'value' => 'kernel_module']);
		$fw_km->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'kernel_module_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_km->textinput('module', 'Kernel module', ['placeholder' => 'tls', 'maxlength' => 64,
			'helptext' => 'Whether this one module is loaded and which loaded modules are built on it. The machine\'s other modules are not read.']);
		$fw_km->submitbutton('btn_kernel_module', 'Is it loaded?', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_km->end_form();
		echo '</div>';
	}
	if ($has_page_probe) {
		echo '<div>';
		$fw_pp = $page->getFormWriter('page_probe_form', ['action' => $base_url . '&tab=diagnostics', 'values' => ['viewer' => 'admin']]);
		$fw_pp->begin_form();
		$fw_pp->hiddeninput('action', '', ['id' => 'page_probe_action', 'value' => 'page_probe']);
		$fw_pp->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'page_probe_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_pp->textinput('page', 'Page', ['placeholder' => '/admin/admin_users', 'maxlength' => 201,
			'helptext' => 'One of the site\'s own pages. The node renders it as a throwaway viewer and reports status, timing, queries, warnings and structure — never its text.']);
		$fw_pp->dropinput('viewer', 'Viewer', ['options' => JobCommandBuilder::PAGE_PROBE_VIEWERS]);
		$fw_pp->submitbutton('btn_page_probe', 'Probe page', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_pp->end_form();
		echo '</div>';
	}
	if ($has_reclaim) {
		echo '<div>';
		$reclaimable = [];
		foreach (JobCommandBuilder::RECLAIM_FILES as $key => $owner) {
			if (!$node->hosts_site() && !in_array($owner, ['host_housekeeping.sh'], true)) { continue; }
			$reclaimable[$key] = JobCommandBuilder::FILE_HEAD_FILES[$key] ?? $key;
		}
		$fw_rc = $page->getFormWriter('reclaim_form', ['action' => $base_url . '&tab=diagnostics']);
		$fw_rc->begin_form();
		$fw_rc->hiddeninput('action', '', ['id' => 'reclaim_action', 'value' => 'reclaim_managed_file']);
		$fw_rc->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'reclaim_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_rc->dropinput('file', 'Reset a host file', ['options' => $reclaimable,
			'helptext' => 'Moves the file aside to a dated copy on the node and runs the installer that owns it. Read it first (Logs, Configuration file): a hand edit may be deliberate.']);
		$fw_rc->submitbutton('btn_reclaim', 'Reset to the platform\'s version', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_rc->end_form();
		echo '</div>';
	}
	if ($has_unban) {
		echo '<div>';
		$fw_ub = $page->getFormWriter('unban_form', ['action' => $base_url . '&tab=diagnostics']);
		$fw_ub->begin_form();
		$fw_ub->hiddeninput('action', '', ['id' => 'unban_action', 'value' => 'unban_address']);
		$fw_ub->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'unban_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_ub->dropinput('jail', 'Lift a ban in', ['options' => $unban_jails]);
		$fw_ub->textinput('address', 'Address', ['placeholder' => '203.0.113.9 or 2001:db8::9', 'maxlength' => 45,
			'helptext' => 'One IPv4 or IPv6 address that fail2ban is holding off on this machine. Nothing else changes: the jail keeps watching, and bans the address again if it earns it.']);
		$fw_ub->submitbutton('btn_unban', 'Lift the ban', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_ub->end_form();
		echo '</div>';
	}
	if ($has_run_installer) {
		echo '<div>';
		$installers = JobCommandBuilder::RUN_INSTALLER_CORE;
		if (!$node->hosts_site()) {
			$installers = array_intersect_key($installers, array_flip(['host_housekeeping.sh', 'install_host_converger.sh']));
		}
		$fw_ri = $page->getFormWriter('run_installer_form', ['action' => $base_url . '&tab=diagnostics']);
		$fw_ri->begin_form();
		$fw_ri->hiddeninput('action', '', ['id' => 'run_installer_action', 'value' => 'run_installer']);
		$fw_ri->hiddeninput(SmAdminCsrf::FIELD, '', ['id' => 'run_installer_csrf', 'value' => SmAdminCsrf::token()]);
		$fw_ri->dropinput('name', 'Installer', ['options' => $installers,
			'helptext' => 'Runs as root through the host runner. Idempotent: the host timer runs every one daily.']);
		$fw_ri->submitbutton('btn_run_installer', 'Run installer', ['class' => 'btn btn-sm btn-outline-secondary']);
		$fw_ri->end_form();
		echo '</div>';
	}
	echo '</div>';
	$page->end_box();
	$shown++;
}

if ($shown === 0) {
	echo '<p class="text-muted">Nothing to ask this node here: its agent offers none of these questions.</p>';
}
