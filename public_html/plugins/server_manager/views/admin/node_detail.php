<?php
/** @joinery-admin level=7 */
/**
 * Server Manager - Node Detail (shell)
 * URL: /admin/server_manager/node_detail?mgn_managed_node_id=N&tab=overview
 *
 * Thin shell: loads the node, dispatches the POST action (NodeDetailActions)
 * at the action's level (SmActionLevels), renders the header + tab nav, and
 * includes the one tab partial. The page opens at 7 (spec declared_permissions
 * Q10: a 7 runs the look actions); below 8 it shows only the tabs that read.
 * Each tab lives in includes/node_detail_tabs/{tab}.php — under includes/, not
 * views/, so a partial is never reachable as a standalone URL that would bypass
 * this file's node loading and the router's level.
 *
 * @version 2.10 - on a server its owner added the unasked-goodbye line names the owner's own disconnect
 * @version 2.9 - a goodbye nothing here asked for says so, and points at its incident
 * @version 2.8 - smNodeName is gone (nothing read it)
 * @version 2.7 - Diagnostics tab: Install Report, Compare edge and direct, Logs, Diagnose and repair
 * @version 2.6 - opens at 7 (its header); each POST action needs its own level; below 8 only the reading tabs
 * @version 2.5 - a node whose agent moved away says so above every tab: managed elsewhere, nothing here reaches it
 * @version 2.4 - Copy tab (specs/site_copy.md WP8)
 * @version 2.3 - drop the local flash-message block; admin_header already renders them (they showed twice)
 * @version 2.2 - Console tab (ad-hoc command on the node, per-node opt-in)
 * @version 2.1
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeMonitorHealth.php'));
require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAdminCsrf.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAssets.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/node_detail_actions_logic.php'));

$session = SessionControl::get_instance();
$session->set_return();
$may_change = Access::allows(8, (int)$session->get_permission());

// Load node
$mgn_managed_node_id = isset($_POST['edit_primary_key_value']) && $_POST['edit_primary_key_value']
	? intval($_POST['edit_primary_key_value'])
	: (isset($_GET['mgn_managed_node_id']) ? intval($_GET['mgn_managed_node_id']) : 0);

if (!$mgn_managed_node_id) {
	header('Location: /admin/server_manager');
	exit;
}

try {
	$node = new ManagedNode($mgn_managed_node_id, TRUE);
	$node->assert_found();
} catch (Exception $e) {
	header('Location: /admin/server_manager');
	exit;
}

$tab = isset($_GET['tab']) ? $_GET['tab'] : 'overview';
$skip_joinery = $node->get('mgn_skip_joinery_checks');
// No Console tab: arbitrary commands are retired platform-wide (decision A1).
// A management node holds no way to run an instruction it composed at runtime on a
// managed node; investigations use the operator's own SSH key, which is not
// recorded — a property given up knowingly, and the reason A1 was argued rather
// than assumed.
$valid_tabs = $skip_joinery
	? ['overview', 'diagnostics', 'jobs', 'api_keys']
	: ['overview', 'diagnostics', 'backups', 'database', 'updates', 'copy', 'jobs', 'api_keys'];
// Below 8 a reader runs the looks and reads; the tabs that change a node are not theirs.
if (!$may_change) {
	$valid_tabs = array_values(array_intersect($valid_tabs, ['overview', 'diagnostics', 'backups', 'jobs']));
}
if (!in_array($tab, $valid_tabs)) {
	$tab = 'overview';
}

$page_regex = '/\/admin\/server_manager/';
$base_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node->key;

// ── POST action dispatch ──
// Validates CSRF once, runs the handler with uniform error handling, and
// returns a redirect URL — or null when there is no known action to handle.
// An action needs its own level (SmActionLevels), whatever the page's.
SmActionLevels::refuse_post('node_detail', $session, $base_url . '&tab=' . $tab);
$redirect = NodeDetailActions::dispatch($node, $session, $base_url, $page_regex);
if ($redirect !== null) {
	header('Location: ' . $redirect);
	exit;
}

// ── DNS publish actions (specs/dns_record_management.md) ──
// The node's site A record — the one certificate issuance waits on — is
// publishable through the shared box instead of hand-typed into a dashboard.
require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeDnsPlan.php'));
// A machine whose agent moved away has its DNS published from where it is managed now.
$dns_box = null;
if ($node->agent_moved_away() === null && $may_change) {
	$dns_return_url = $base_url . '&tab=overview';
	$dns_result = DnsPublishBox::handle(array_merge($_GET, $_POST), function () use ($node) {
		return NodeDnsPlan::forNode($node);
	}, $dns_return_url);
	if ($dns_result !== null && $dns_result->redirect !== null) {
		header('Location: ' . $dns_result->redirect);
		exit;
	}
	$dns_box = DnsPublishBox::build(NodeDnsPlan::forNode($node), array_merge($_GET, $_POST), $dns_return_url);
}

// ── Page rendering ──

$node_name = htmlspecialchars($node->get('mgn_name'));

$page = new AdminPage();
$page->admin_header([
	'menu-id' => 'server-manager',
	'page_title' => $node->get('mgn_name'),
	'readable_title' => $node->get('mgn_name'),
	'breadcrumbs' => [
		'Server Manager' => '/admin/server_manager',
		$node->get('mgn_name') => '',
	],
	'session' => $session,
]);

echo SmAssets::script_tag();

// Flash messages are rendered by admin_header (AdminPage::renderFlashMessages)
// — rendering them here as well showed every one twice.

// ── Tab navigation ──
?>
<ul class="nav nav-tabs mb-3">
	<li class="nav-item"><a class="nav-link <?php echo $tab === 'overview' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=overview">Overview</a></li>
	<?php if (!$skip_joinery): ?>
		<li class="nav-item"><a class="nav-link <?php echo $tab === 'backups' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=backups">Backups</a></li>
		<li class="nav-item"><a class="nav-link <?php echo $tab === 'database' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=database">Database</a></li>
		<li class="nav-item"><a class="nav-link <?php echo $tab === 'updates' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=updates">Updates</a></li>
		<li class="nav-item"><a class="nav-link <?php echo $tab === 'copy' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=copy">Copy</a></li>
	<?php endif; ?>
	<li class="nav-item"><a class="nav-link <?php echo $tab === 'diagnostics' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=diagnostics">Diagnostics</a></li>
	<li class="nav-item"><a class="nav-link <?php echo $tab === 'jobs' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=jobs">Jobs</a></li>
	<li class="nav-item"><a class="nav-link <?php echo $tab === 'api_keys' ? 'active' : ''; ?>" href="<?php echo $base_url; ?>&tab=api_keys">API Keys</a></li>
</ul>

<?php
// A machine whose agent said goodbye is managed from somewhere else now (or by
// nobody); what this page holds about it stops at that moment.
if ($node->agent_moved_away() !== null) {
	echo '<div class="jy-callout jy-callout-info mb-3"><strong>' . htmlspecialchars($node->agent_moved_away_text()) . '</strong> '
		. 'Nothing here reaches this machine any more: no jobs, backups or updates are sent to it, and its figures are from before then.'
		. ($node->get('mgn_uptime_enabled') ? ' This management node still checks from outside that its site answers.' : '')
		. (!$node->agent_left_unasked() ? '' : (JoinedServers::is_owner_added($node)
			? ' Nothing here asked it to leave. Its owner can disconnect it from the server itself; if they did, say so on its incident.'
			: ' Nothing here asked it to leave. If that was you, say so on its incident; if not, treat the machine as broken into.'))
		. '</div>';
}

// ── Tab body ──
require(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/' . $tab . '.php'));

$page->admin_footer();
?>
