<?php
/** @joinery-admin class=keys */
/**
 * Management Node — connect this machine's agent to a management node.
 *
 * The whole exchange shares no secret: this page records the management
 * node's URL, the root agent generates its own keypair and asks to join, and
 * a person approves the request on the management node after comparing the
 * key fingerprint both screens show (Phase 1.5, decision A6).
 *
 * @version 1.25 - a deployed management node's sign-in names the username admin, which always works; the address
 *                works only when the node accepted it
 * @version 1.24 - the database logs name the mailbox's hourly counts and filed delivery reports
 * @version 1.23 - Deploy a management node: a new server at a provider or one the owner already has, set up as a
 *                 management node and then joined from the card above (specs/server_rollouts.md D7)
 * @version 1.22 - the database logs read any rows of the last week and name the error table and the outbox
 * @version 1.21 - the host converger log names its container path too
 * @version 1.20 - the log list names the follow_main pull log (a box that follows git main)
 * @version 1.19 - the log list names Apache's joinery-http2.conf among the configuration files
 * @version 1.18 - a management node that answers it no longer knows this machine (the agent's disowned_time, agent 1.128.0)
 *                is said so, with Disconnect as the way to connect again; Disconnect keeps ?connect_to=
 * @version 1.17 - ?connect_to= fills in the management node's address, and a waiting request links to that node's
 *                account page so its owner can claim it with nothing copied
 * @version 1.16 - a site the operator hosts offers no Disconnect, and says why
 * @version 1.15 - the log list names the converger's log where root keeps it (specs/shell_command_audit.md D1)
 * @version 1.14 - The agent's on/off switch and the "Turn off the agent" card are gone: the agent runs on every machine,
 *                 and the page is about joining a management node; What the agent does splits what it does on its own from what
 *                 it does for a management node (it takes no backups); log access says it starts off
 * @version 1.13 - Emergency root access card beside log access, where the install offered it: on until the owner turns it off,
 *                 and then off for good (specs/implemented/beta_break_glass_root_access.md 4.2)
 * @version 1.12 - The Help panel card says when support_url is set but is not an https address
 * @version 1.11 - The Help panel card names the upgrade source as the desk a blank support_url asks
 * @version 1.10 - The Help panel card says it is off while support_url is blank
 * @version 1.9 - The Help panel card: whether the panel sends this site's facts, and live reads by a joined node
 * @version 1.8 - The agent switch says it takes effect at the host converger's next run, within a minute or two (B24)
 * @version 1.7 - The lists state their own bullets (the admin theme resets list-style, so "What the agent does" showed as
 *                plain lines); Extra permissions names every log and host file the switch opens, as always-visible bullets,
 *                in place of the "What can it read?" disclosure
 * @version 1.6 - Page heading; one Management card (status, connection, fingerprint, connect/disconnect), a list of what the
 *                agent does, a Log access section, and a guarded foot: turning the agent off needs the words
 *                "disable agent" typed into a confirmation dialog
 * @version 1.5 - Shortened the page text: one-line intro, log-access detail folded into a "What can it read?" disclosure
 *                (same wording, nothing dropped), shorter connection and turn-off notes
 * @version 1.4 - the log-access switch names everything it grants: the site logs, a service's journal and
 *                the host configuration files, and says member data and keys are never sent
 *                (specs/agent_recipes_and_vocabulary.md, rule 8)
 * @version 1.3 - The log-access switch (specs/agent_log_access.md), between the agent switch and the
 *                connection: what a connected management node may read of this site's logs, in
 *                the owner's words, with the switch beside the explanation
 * @version 1.2 - The agent's own on/off switch, above everything else: none of the rest of this
 *                page means anything on a machine that is not running one
 * @version 1.1 - Disconnect: the node ends the connection from its own side (either side can);
 *                the agent says one signed goodbye, deletes its key, and serves only local work
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$page_vars = process_logic(admin_management_node_logic(array_merge($_GET, $_POST)));

$session         = $page_vars['session'];
$request         = $page_vars['request'];
$state           = $page_vars['state'];
$leave_request   = $page_vars['leave_request'];
$agent_installed = $page_vars['agent_installed'];
$log_access      = $page_vars['log_access'];
$log_access_switched = $page_vars['log_access_switched'];
$root_access_offered = $page_vars['root_access_offered'];
$root_access     = $page_vars['root_access'];
$root_access_switched = $page_vars['root_access_switched'];
$installer_hint  = $page_vars['installer_hint'];
$error           = $page_vars['error'];
$requested       = $page_vars['requested'];
$cancelled       = $page_vars['cancelled'];

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'system-management-node',
	'readable_title' => 'Management Node',
	'breadcrumbs'    => array(
		'System'          => '',
		'Management Node' => '',
	),
	'session' => $session,
));

$self = '/admin/admin_management_node';

if ($error) {
	echo '<div class="alert alert-danger" role="alert">' . htmlspecialchars($error) . '</div>';
}
if ($cancelled) {
	echo '<div class="alert alert-info" role="alert">Request cancelled. Nothing was shared, so there is nothing to undo.</div>';
}

$status      = is_array($state) ? (string)($state['status'] ?? '') : '';
$fingerprint = is_array($state) ? (string)($state['fingerprint'] ?? '') : '';
$fpr_display = $fingerprint !== '' ? trim(chunk_split($fingerprint, 4, ' ')) : '';

echo '<p class="text-muted" style="max-width:46rem;">The agent looks after this machine: it watches its health and repairs what it can. '
   . 'It connects to nothing on its own. Connecting it to a management node lets an administrator there run backups, upgrades and checks from one dashboard. '
   . 'No password or key is shared: the agent makes its own key, and an administrator approves it after matching the fingerprints.</p>';

if (!$agent_installed) {
	echo '<div class="alert alert-warning" role="alert">'
	   . '<strong>Not installed yet.</strong> It installs by itself at the host converger\'s next run, within a minute or two. If it has not after that, run this on the machine:'
	   . '<div class="mt-2"><code>' . htmlspecialchars($installer_hint) . '</code></div>'
	   . '</div>';
}

// ---- Management: is this machine managed, and everything about that ------
$is_managed = $status === 'connected';
// The management node answers that it does not know this machine: it let the
// site go from its side (its owner stopped the management there, or the node
// was removed). The agent keeps the connection and reports the answer; ending
// it here is the admin's press.
$disowned_since = $is_managed ? trim((string)($state['disowned_time'] ?? '')) : '';
// The management node that sent the admin here to connect ("Add a server I
// already run"), kept through a Disconnect so the form comes back filled in.
$connect_to = trim((string)($_GET['connect_to'] ?? ''));
if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $connect_to)) {
	$connect_to = '';
}
if ($disowned_since !== '') {
	$badge_class = 'bg-warning text-dark'; $badge_text = 'No longer managed';
} elseif ($is_managed) {
	$badge_class = 'bg-success'; $badge_text = 'Managed';
} elseif ($request !== null && $status === 'pending' && $fpr_display !== '') {
	$badge_class = 'bg-warning text-dark'; $badge_text = 'Waiting for approval';
} elseif ($request !== null) {
	$badge_class = 'bg-secondary'; $badge_text = 'Connecting';
} else {
	$badge_class = 'bg-secondary'; $badge_text = 'Not managed';
}

echo '<div class="card mb-3" style="max-width:46rem;"><div class="card-body">';
echo '<h5 class="card-title mb-2">Management <span class="badge ' . $badge_class . '">' . $badge_text . '</span></h5>';

if ($is_managed) {
	if ($disowned_since !== '') {
		echo '<div class="alert alert-warning" role="alert">'
		   . '<strong>' . htmlspecialchars((string)($state['url'] ?? 'The management node')) . ' has stopped managing this site.</strong> '
		   . 'Since ' . htmlspecialchars(LibraryFunctions::convert_time($disowned_since, 'UTC', $session->get_timezone(), 'M j, Y g:i a'))
		   . ' it answers that it does not know this machine: the management was ended there, or this site was removed from it. '
		   . 'Nothing is updated, watched or backed up from there now. '
		   . (empty($page_vars['hosted_here'])
				? 'Disconnect below to end the connection on this side too. After that this site can be connected again, to it or to another management node.'
				: 'This site is hosted by it, so write to its support rather than disconnecting.')
		   . '</div>';
	}
	echo '<p class="mb-2">This site ' . ($disowned_since !== '' ? 'was connected to' : 'is managed by') . ' <code>' . htmlspecialchars((string)($state['url'] ?? '')) . '</code>';
	if (!empty($state['node_slug']) || !empty($state['node_id'])) {
		echo ' as <strong>' . htmlspecialchars((string)($state['node_slug'] ?? '')) . '</strong>'
		   . (!empty($state['node_id']) ? ' (node #' . (int)$state['node_id'] . ')' : '');
	}
	echo '.</p>';
	if ($fpr_display !== '') {
		echo '<p class="mb-2">This machine\'s key fingerprint: <code>' . htmlspecialchars($fpr_display) . '</code></p>';
	}

	if ($leave_request !== null) {
		echo '<div class="alert alert-warning" role="alert">'
		   . '<strong>Disconnecting.</strong> The agent finishes any running job, then leaves. '
		   . 'If this does not change shortly, the agent is not running.</div>';
		echo '<form method="POST" action="' . $self . '">'
		   . '<input type="hidden" name="action" value="cancel_disconnect">'
		   . '<button type="submit" class="btn btn-secondary">Cancel the disconnect</button>'
		   . '</form>';
	} elseif (!empty($page_vars['hosted_here'])) {
		echo '<p class="text-muted">This site is hosted by its management node, so it stays connected: its email, '
		   . 'backups and updates run through it.</p>';
	} else {
		echo '<p class="text-muted">Either side can end the connection. '
		   . 'Leaving here makes the agent tell the management node to forget this machine\'s key and go back to local work only.</p>';
		echo '<form method="POST" action="' . $self . '" '
		   . 'data-jy-confirm="Disconnect from this management node? It stops managing this site, and reconnecting starts a fresh introduction.">'
		   . '<input type="hidden" name="action" value="disconnect">'
		   . ($connect_to !== '' ? '<input type="hidden" name="connect_to" value="' . htmlspecialchars($connect_to) . '">' : '')
		   . '<button type="submit" class="btn btn-outline-danger">Disconnect</button>'
		   . '</form>';
	}

} elseif ($request !== null) {
	// A request is on the table. What we show depends on how far the agent got.
	if ($status === 'pending' && $fpr_display !== '') {
		echo '<p class="mb-2">Request sent to <code>'
		   . htmlspecialchars((string)($state['url'] ?? $request['url'] ?? '')) . '</code>. This machine\'s key fingerprint:</p>';
		echo '<p><code style="font-size:1.5em;">' . htmlspecialchars($fpr_display) . '</code></p>';
		echo '<p class="text-muted">An administrator must approve it on the management node, <strong>only if the fingerprint there matches this one exactly</strong>.</p>';
		// A management node that gives its members accounts ties this request
		// to the account that claims it: the fingerprint rides in the link, so
		// nothing is copied by hand, and its own sign-in decides whose it is.
		$claim_at = rtrim((string)($state['url'] ?? $request['url'] ?? ''), '/');
		if (preg_match('#^https://[^/\s]+$#', $claim_at)) {
			echo '<p class="mb-1">Have an account at that management node? Sign in there and it is added to your account:</p>'
			   . '<p><a class="btn btn-primary" href="' . htmlspecialchars($claim_at . '/profile/server_manager?claim=' . rawurlencode($fingerprint)) . '">'
			   . 'Add this server to my account there</a></p>';
		}
	} elseif ($status === 'rejected') {
		echo '<div class="alert alert-danger" role="alert">'
		   . '<strong>The request was rejected.</strong> If that was a mistake, cancel below and ask again.</div>';
	} elseif ($status === 'error') {
		echo '<div class="alert alert-danger" role="alert">'
		   . '<strong>The agent could not reach the management node.</strong> '
		   . htmlspecialchars((string)($state['error'] ?? '')) . '<br>'
		   . '<span class="small">It keeps retrying. Fix the URL or the network and this updates by itself.</span></div>';
	} else {
		echo '<p class="text-muted">Request recorded. Waiting for the agent to pick it up. '
		   . 'If this does not change shortly, the agent is not running.</p>';
	}
	echo '<form method="POST" action="' . $self . '">'
	   . '<input type="hidden" name="action" value="cancel">'
	   . '<button type="submit" class="btn btn-secondary">Cancel this request</button>'
	   . '</form>';

} else {
	echo '<p class="text-muted">This site is not managed by anything. It still runs its own backups and upgrades.</p>';
	if ($status === 'rejected') {
		echo '<div class="alert alert-warning" role="alert">The previous request was rejected on the management node. You can ask again below.</div>';
	}
	$formwriter = $page->getFormWriter('management_node_form');
	$formwriter->begin_form();
	$formwriter->hiddeninput('action', '', array('value' => 'connect'));
	// A management node that sent the owner here (its "Add a server I
	// already run") names itself in the address: filled in, never submitted.
	$prefill = $connect_to;
	$formwriter->textinput('management_node_url', 'Management node URL', array(
		'placeholder' => 'https://manage.example.com',
		'value'       => $prefill,
		'required'    => true,
		'helptext'    => 'Just the address. Nothing secret goes here.',
	));
	$formwriter->submitbutton('btn_connect', 'Connect', array('class' => 'btn btn-primary'));
	$formwriter->end_form();
}
echo '</div></div>';

// ---- Deploy a management node (specs/server_rollouts.md D7) ----------------
// On a site that has none: a new server at a provider, or one the owner
// already has, set up as a management node, then joined from the card above.
$mn_run = $page_vars['mn_run'];
if ($mn_run !== null || (!$is_managed && $request === null)) {
	echo '<div class="card mb-3" id="deploy" style="max-width:46rem;"><div class="card-body">';
	echo '<h5 class="card-title mb-2">Deploy a management node</h5>';
	if ($page_vars['mn_password'] !== '') {
		echo '<div class="alert alert-warning" role="alert"><div><p class="mb-2"><strong>The management node\'s first password.</strong> '
		   . 'Copy it now: it is not shown again. Sign in with it once the node is installed; it then asks for a new one. '
		   . 'The new node has no other way in yet: if you lose it before signing in, delete that server and deploy again.</p>'
		   . PublicPageBase::copy_field($page_vars['mn_password']) . '</div></div>';
	}
	if ($mn_run !== null) {
		$mn_status = (string)$mn_run->get('sro_status');
		$mn_domain = $mn_run->field('domain');
		if ((string)$mn_run->get('sro_target') === 'brought' && in_array($mn_status, array('waiting', 'confirming'), true)) {
			echo ServerRolloutView::broughtBox($mn_run, array(
				'confirm' => 'mn_brought_confirm', 'refuse' => 'mn_brought_refuse',
				'new_command' => 'mn_brought_new_command', 'cancel' => 'mn_rollout_cancel',
			), 'the management node setup, and root SSH login on it is turned off');
		} elseif ($mn_run->isLive()) {
			$lines = array(
				'awaiting_grant' => 'Waiting to start.',
				'ready'          => 'Creating the server…',
				'creating'       => 'Creating the server…',
				'booting'        => 'Server created; waiting for it to boot…',
				'provisioning'   => 'Installing Joinery with Server Manager on it. This takes up to an hour; this page says when it is done.',
			);
			echo '<p>⏳ ' . htmlspecialchars($lines[$mn_status] ?? $mn_status) . ' <a href="">Refresh</a></p>';
			if ((string)$mn_run->get('sro_error') !== '') {
				echo '<p class="text-muted small">' . htmlspecialchars((string)$mn_run->get('sro_error')) . '</p>';
			}
			if ($mn_status === 'awaiting_grant' || ($mn_status === 'provisioning' && (string)$mn_run->get('sro_target') === 'brought')) {
				echo AdminPage::action_button('Cancel', $self, array('hidden' => array('action' => 'mn_rollout_cancel'),
					'class' => 'btn btn-sm btn-secondary'));
			}
		} elseif ($mn_status === 'done') {
			$node_url = $mn_run->field('node_url');
			$node_ip = $mn_run->field('node_ip');
			echo '<p><strong>Your management node is installed</strong> at <code>' . htmlspecialchars($node_ip) . '</code>.</p>'
			   . '<ol style="list-style:decimal;padding-left:1.25rem;">'
			   . '<li>Point <code>' . htmlspecialchars($mn_domain) . '</code> (its A record) at <code>' . htmlspecialchars($node_ip)
			   . '</code>, if it does not yet. The node gets its certificate once it does.</li>'
			   . '<li>Sign in at <a href="' . htmlspecialchars($node_url) . '" target="_blank" rel="noopener">' . htmlspecialchars($node_url)
			   . '</a> with the username <code>admin</code> and the password shown when you started. '
			   . 'It asks you for a new one. Your address, ' . htmlspecialchars($mn_run->field('admin_email'))
			   . ', also signs in once the node has accepted it: an address at a domain that takes no mail is left off the account.</li>'
			   . '<li>Join this site to it. You approve the request there after matching the fingerprint.</li></ol>';
			if (!$is_managed && $request === null) {
				echo '<p><a class="btn btn-primary" href="' . htmlspecialchars($self . '?connect_to=' . rawurlencode($node_url)) . '">'
				   . 'Join this site to it</a></p>';
			}
			echo AdminPage::action_button('Dismiss', $self, array('hidden' => array('action' => 'mn_rollout_dismiss'),
				'class' => 'btn btn-sm btn-secondary'));
		} else {
			echo '<div class="alert alert-danger" role="alert"><strong>The deployment did not finish.</strong> '
			   . htmlspecialchars((string)$mn_run->get('sro_error')) . '</div>';
			if ((string)$mn_run->get('sro_failed_log') !== '') {
				echo '<details class="mb-2"><summary class="small">The end of the server\'s log</summary><pre style="max-height:20rem;'
				   . 'overflow:auto;font-size:.8rem;">' . htmlspecialchars((string)$mn_run->get('sro_failed_log')) . '</pre></details>';
			}
			echo AdminPage::action_button('Dismiss', $self, array('hidden' => array('action' => 'mn_rollout_dismiss'),
				'class' => 'btn btn-sm btn-secondary'));
		}
	} else {
		echo '<p class="text-muted">A management node is a Joinery site with Server Manager, on its own server, from which '
		   . 'this site and others are backed up, upgraded and watched. It needs a domain name of its own and a server with '
		   . 'at least 1 GB of memory.</p>';
		echo '<h6 class="mt-3">At a cloud provider</h6>';
		$mf = $page->getFormWriter('mn_made_form');
		echo $mf->begin_form();
		$mf->hiddeninput('action', '', array('value' => 'mn_deploy'));
		$mf->hiddeninput('mn_target', '', array('value' => 'made'));
		$mf->textinput('mn_domain', 'Domain name', array('placeholder' => 'manage.example.com',
			'helptext' => 'Point it at the server once this page shows its address.'));
		$mf->textinput('mn_admin_email', 'Its first administrator\'s email', array('value' => $page_vars['mn_email']));
		$providers = (array)$page_vars['mn_providers'];
		$region_fields = array();
		foreach (array_keys($providers) as $key) {
			$region_fields[] = 'mn_region_' . $key;
		}
		$rules = array();
		foreach (array_keys($providers) as $key) {
			$rules[$key] = array('show' => array('mn_region_' . $key),
				'hide' => array_values(array_diff($region_fields, array('mn_region_' . $key))));
		}
		$mf->dropinput('mn_provider', 'Cloud provider', array(
			'value' => isset($providers['linode']) ? 'linode' : (string)array_key_first($providers),
			'options' => $providers, 'visibility_rules' => $rules,
		));
		foreach (array_keys($providers) as $key) {
			$choices = ComputeDriverRegistry::regionChoices($key);
			if ($choices) {
				$mf->dropinput('mn_region_' . $key, 'Region', array(
					'value' => ComputeDriverRegistry::DEFAULT_REGIONS[$key] ?? (string)array_key_first($choices),
					'options' => $choices,
				));
			}
		}
		$mf->passwordinput('mn_token', 'API token', array(
			'helptext' => 'Made for this one job, with read and write access to servers (Linode: cloud.linode.com/profile/tokens, '
				. 'Linodes Read/Write; Hetzner: the project\'s Security, API tokens, Read & Write). Used once and not kept.',
		));
		$mf->submitbutton('btn_mn_made', 'Create the server and deploy', array('class' => 'btn btn-primary'));
		echo $mf->end_form();
		echo '<p class="text-muted small">One small server (the provider\'s smallest with 1 GB), billed to your account there.</p>';

		echo '<h6 class="mt-3">Or on a server you already have</h6>';
		$bf = $page->getFormWriter('mn_brought_form');
		echo $bf->begin_form();
		$bf->hiddeninput('action', '', array('value' => 'mn_deploy'));
		$bf->hiddeninput('mn_target', '', array('value' => 'brought'));
		$bf->textinput('mn_b_domain', 'Domain name', array('placeholder' => 'manage.example.com'));
		$bf->textinput('mn_b_admin_email', 'Its first administrator\'s email', array('value' => $page_vars['mn_email']));
		echo '<p class="small"><strong>Before you go on:</strong> '
		   . htmlspecialchars((new ManagementNodeRolloutPayload())->beforeCommandNotice()) . '</p>';
		$bf->checkboxinput('mn_ack', 'I understand, and this server runs nothing else', array('checked' => false));
		$bf->submitbutton('btn_mn_brought', 'Show the command', array('class' => 'btn btn-secondary'));
		echo $bf->end_form();
	}
	echo '</div></div>';
}

// ---- What the agent does (illustrative, not exhaustive) -------------------
// The admin theme resets every list to list-style:none, so the lists on this page state their own bullets.
$bullets = 'list-style:disc;padding-left:1.25rem;margin:0 0 .75rem;';
echo '<div class="card mb-3" style="max-width:46rem;"><div class="card-body">';
echo '<h5 class="card-title mb-2">What the agent does</h5>';
echo '<p class="mb-1">On its own, connected or not:</p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Checks that the web server, database and other services answer, and restarts one that is stuck</li>'
   . '<li>Keeps the brute-force blocker (fail2ban) running</li>'
   . '<li>Puts back the site\'s program files when they differ from the signed release</li>'
   . '<li>Renews a certificate near expiry, and warns when the disk is nearly full</li>'
   . '<li>Makes sure it comes back after a crash or a reboot</li>'
   . '</ul>';
echo '<p class="mb-1">For a connected management node:</p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Applies code upgrades and security updates</li>'
   . '<li>Reports health, disk and certificates to its dashboard</li>'
   . '<li>Copies or moves the site to another machine</li>'
   . '</ul>';
echo '<p class="text-muted small mt-2 mb-0">When something needs a person, this admin shows a notice and the site\'s superadmins get an email; a connected management node shows it as an incident instead.</p>';
echo '</div></div>';

// ---- Log access -----------------------------------------------------------
// What a connected management node may read of this site's logs. The agent
// enforces it: a log request arriving while this is off is refused on this
// machine, whatever the management node says.
if ($log_access_switched === 'on') {
	echo '<div class="alert alert-info" role="alert">Log access is on. A connected management node can read this site\'s redacted log excerpts.</div>';
} elseif ($log_access_switched === 'off') {
	echo '<div class="alert alert-info" role="alert">Log access is off. The agent refuses every log request from a management node from now on.</div>';
}
echo '<div class="card mb-3" style="max-width:46rem;"><div class="card-body">';
echo '<h5 class="card-title mb-2">Extra permissions: logs and host configuration <span class="badge ' . ($log_access ? 'bg-success' : 'bg-secondary') . '">' . ($log_access ? 'On' : 'Off') . '</span></h5>';
echo '<p class="mb-2">Turning this on lets a connected management node read the files below, and only these. '
   . 'Off until you turn it on; it has no effect until this machine is connected.</p>';

echo '<p class="mb-1"><strong>Site logs</strong> <span class="text-muted small">(last 200 lines, and the previous day\'s copy)</span></p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Error log: <code>logs/error.log</code></li>'
   . '<li>Scheduled tasks log: <code>logs/cron_scheduled_tasks.log</code></li>'
   . '<li>AI worker log: <code>logs/joinery_ai_worker.log</code></li>'
   . '<li>Install executor log: <code>logs/install_executor.log</code></li>'
   . '<li>Host converger log: <code>/var/log/joinery/host_converger.' . htmlspecialchars(basename(PathHelper::getSiteRoot())) . '.log</code> (in a site container <code>/var/lib/joinery/sites/' . htmlspecialchars(basename(PathHelper::getSiteRoot())) . '/host_converger.log</code>; the journal on a host with a data root)</li>'
   . '<li>Pull log, on a box that follows git main: <code>logs/follow_main.log</code></li>'
   . '<li>PostgreSQL cluster log</li>'
   . '</ul>';

echo '<p class="mb-1"><strong>Database logs</strong> <span class="text-muted small">(any rows of the last week, 200 at a time, selected columns only)</span></p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Logins: who and when, not the address</li>'
   . '<li>Requests: feature, action, result and timing, not the address</li>'
   . '<li>Events</li>'
   . '<li>Form errors: the error and the page, not what was typed</li>'
   . '<li>Webhooks: provider, event and result, not the payload</li>'
   . '<li>Errors: the site\'s error table</li>'
   . '<li>Outbox: when the site sent mail, which kind (its template, such as password reset or a payment reminder) and to which domain. Never an address, a subject or a body, and never the mail members write or forward themselves.</li>'
   . '<li>Mailbox, where the Mailbox plugin runs: how many messages each of this site\'s mail domains received in each hour and what became of them (stored, forwarded, rejected, filed as a report), as counts only; and the delivery reports from mail providers it filed (when, which provider, whether it could be read). Never who wrote, what about, or any address.</li>'
   . '</ul>';

echo '<p class="mb-1"><strong>System service logs</strong> <span class="text-muted small">(last 200 lines)</span></p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Apache, PostgreSQL, cron, fail2ban and the Joinery agent</li>'
   . '<li>Unattended upgrades, apt-daily, apt-daily-upgrade, logrotate, fstrim, e2scrub_all and man-db</li>'
   . '</ul>';

echo '<p class="mb-1"><strong>Host configuration files</strong> <span class="text-muted small">(first 400 lines)</span></p>';
echo '<ul style="' . $bullets . '">'
   . '<li>fail2ban: <code>/etc/fail2ban/jail.local</code>, <code>jail.d/joinery-sshd.local</code>, <code>jail.d/joinery-apache.local</code></li>'
   . '<li>Apache: <code>/etc/apache2/apache2.conf</code>, <code>mods-available/mpm_event.conf</code>, <code>conf-available/joinery-remoteip.conf</code>, <code>conf-available/joinery-http2.conf</code>, this site\'s <code>sites-available</code> files</li>'
   . '<li>PHP-FPM: <code>/etc/php/*/fpm/php.ini</code></li>'
   . '<li>Logging: <code>/etc/systemd/journald.conf.d/size-limit.conf</code>, this site\'s <code>/etc/logrotate.d</code> file</li>'
   . '<li>Scheduled tasks: this site\'s, the agent\'s and certbot\'s files in <code>/etc/cron.d/</code></li>'
   . '<li>Updates: <code>/etc/apt/apt.conf.d/20auto-upgrades</code>, <code>50unattended-upgrades</code></li>'
   . '<li>Docker: <code>/etc/docker/daemon.json</code></li>'
   . '<li>Hardening: <code>/etc/sysctl.d/99-security.conf</code></li>'
   . '<li>Mail: <code>/etc/postfix/main.cf</code>, <code>master.cf</code>, and the rspamd files in <code>/etc/rspamd/local.d/</code> and <code>override.d/options.inc</code></li>'
   . '</ul>';

echo '<p class="mb-1"><strong>Never read or sent</strong></p>';
echo '<ul style="' . $bullets . '">'
   . '<li>Member addresses, submitted form contents and webhook payloads</li>'
   . '<li>Files holding keys or passwords, such as the mail signing keys, the certificates and <code>Globalvars_site.php</code></li>'
   . '<li>Passwords, tokens and the personal half of email addresses are masked on this machine before anything leaves it</li>'
   . '</ul>';
echo '<p class="text-muted small mb-3">When this is off, every such request is refused here and the management node is told why.</p>';
echo '<form method="POST" action="' . $self . '" class="d-inline">'
   . '<input type="hidden" name="action" value="' . ($log_access ? 'log_access_off' : 'log_access_on') . '">'
   . '<button type="submit" class="btn btn-sm ' . ($log_access ? 'btn-outline-secondary' : 'btn-primary') . '">'
   . ($log_access ? 'Turn off log access' : 'Turn on log access') . '</button>'
   . '</form>';
echo '</div></div>';

// ---- Emergency root access (beta) ------------------------------------------
// Only where the install said the management node keeps this machine's root
// password for the beta. One-way: there is no button that turns it back on.
if ($root_access_offered) {
	if ($root_access_switched === 'off') {
		echo '<div class="alert alert-info" role="alert">Emergency root access is off. The management node\'s operator removes the password from your server; this cannot be undone.</div>';
	}
	echo '<div class="card mb-3" style="max-width:46rem;"><div class="card-body">';
	echo '<h5 class="card-title mb-2">Emergency root access (beta) <span class="badge ' . ($root_access ? 'bg-success' : 'bg-secondary') . '">' . ($root_access ? 'On' : 'Off') . '</span></h5>';
	if ($root_access) {
		echo '<p class="mb-2">If an update breaks your server badly enough that the agent cannot reach it, the management node\'s operator '
		   . 'can log in as root to fix it. The password is locked so only that operator can read it, and every time it is read is recorded. '
		   . 'It is removed for everyone when the beta ends.</p>';
		echo '<p class="text-muted small mb-3">Turning this off has the password removed, and cannot be undone: it cannot be turned back on.</p>';
		echo '<form method="POST" action="' . $self . '" class="d-inline" data-jy-confirm="Turn off emergency root access? This cannot be undone.">'
		   . '<input type="hidden" name="action" value="root_access_off">'
		   . '<button type="submit" class="btn btn-sm btn-outline-secondary">Turn off emergency root access</button>'
		   . '</form>';
	} else {
		echo '<p class="mb-0">You turned this off. It cannot be turned back on.</p>';
	}
	echo '</div></div>';
}

// ---- The Help panel: what it may send, and live reads ----------------------
// The support desk this site asks (support_chatbot.md, Consent). The
// panel asks the first question once; this is where it is changed.
$support_consent = SupportChatClient::consent();
echo '<div class="card mb-3" style="max-width:46rem;"><div class="card-body">';
echo '<h5 class="card-title mb-2">The Help panel</h5>';
if (!SupportChatClient::enabled()) {
	$support_url = trim((string)Globalvars::get_instance()->get_setting('support_url', true, true));
	echo $support_url !== ''
		? '<p class="mb-0">Off: <a href="/admin/admin_settings">support_url</a> is set to <code>' . htmlspecialchars($support_url) . '</code>, which is not an https://host address. The Help button appears once it names an https management node, or once it is blank and the upgrade source does.</p>'
		: '<p class="mb-0">Off: no support desk is set. The Help button appears once <a href="/admin/admin_settings">support_url</a>, or the upgrade source when it is blank, names an https management node.</p>';
	echo '</div></div>';
} else {
echo '<p class="mb-2">The Help button asks the support desk at <strong>' . htmlspecialchars(SupportChatClient::destinationHost()) . '</strong>. '
   . 'With this site\'s facts, the first message of each question carries what a problem report carries (versions, plugins, the names of changed settings, recent error lines, masked) '
   . 'and the page it was asked from; the person asking sees all of it before the first one is sent.</p>';
echo '<p class="mb-1">Site facts: <strong>' . ($support_consent['answered'] ? ($support_consent['bundle'] ? 'sent' : 'not sent') : 'not decided yet') . '</strong>.</p>';
echo '<form method="POST" action="' . $self . '" class="d-inline"><input type="hidden" name="action" value="' . ($support_consent['bundle'] ? 'support_facts_off' : 'support_facts_on') . '">'
   . '<button type="submit" class="btn btn-sm btn-outline-secondary mb-3">' . ($support_consent['bundle'] ? 'Stop sending them' : 'Send them') . '</button></form>';
echo '<p class="mb-2">Live reads: <strong>' . ($support_consent['live_reads'] ? 'allowed' : 'not allowed') . '</strong>. '
   . htmlspecialchars(SupportPanel::LIVE_READS_TEXT) . ' Only where this site is joined to that node, and only within what log access above allows.</p>';
echo '<form method="POST" action="' . $self . '" class="d-inline"><input type="hidden" name="action" value="' . ($support_consent['live_reads'] ? 'support_reads_off' : 'support_reads_on') . '">'
   . '<button type="submit" class="btn btn-sm ' . ($support_consent['live_reads'] ? 'btn-outline-secondary' : 'btn-primary') . '">'
   . ($support_consent['live_reads'] ? 'Stop live reads' : 'Allow live reads') . '</button></form>';
echo '</div></div>';
}

$page->admin_footer();
