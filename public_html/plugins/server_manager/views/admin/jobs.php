<?php
/** @joinery-admin level=7 */
/**
 * Server Manager - Job History
 * URL: /admin/server_manager/jobs
 *
 * @version 1.5 - the filter lists have the look of the form fields
 * @version 1.4 - text cells go to the row helper unescaped, HTML cells as Markup
 * @version 1.3 - completed routine jobs (ManagementJob::ROUTINE_TYPES) are left out unless their type is picked
 * @version 1.2 - a hidden site's jobs are left out unless ?show_all=1 (or the site is picked)
 * @version 1.1
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));

// Job pages open at 7 (Q11).
$session = SessionControl::get_instance();
$session->set_return();

$numperpage = 30;
$offset = LibraryFunctions::fetch_variable_local($_GET, 'offset', 0);
// Whitelist sort column and direction — the Multi order_by interpolates the
// column name raw (SystemBase), so an un-whitelisted value is SQL injection (S-6).
$sort_whitelist = ['mjb_management_job_id', 'mjb_job_type', 'mjb_status', 'mjb_create_time',
	'mjb_started_time', 'mjb_completed_time', 'mjb_mgn_managed_node_id'];
$sort = LibraryFunctions::fetch_variable_local($_GET, 'sort', 'mjb_management_job_id');
if (!in_array($sort, $sort_whitelist, true)) { $sort = 'mjb_management_job_id'; }
$sdirection = strtoupper(LibraryFunctions::fetch_variable_local($_GET, 'sdirection', 'DESC'));
if ($sdirection !== 'ASC' && $sdirection !== 'DESC') { $sdirection = 'DESC'; }

$search_criteria = ['deleted' => false];
// A site hidden from the dashboard keeps its jobs, out of sight with it.
$show_all = !empty($_GET['show_all']);

// Optional filters
if (isset($_GET['node_id']) && $_GET['node_id']) {
	$search_criteria['node_id'] = intval($_GET['node_id']);
} elseif (!$show_all) {
	$search_criteria['node_listed'] = true;
}
if (isset($_GET['status']) && $_GET['status']) {
	$search_criteria['status'] = $_GET['status'];
}
if (isset($_GET['job_type']) && $_GET['job_type']) {
	$search_criteria['job_type'] = $_GET['job_type'];
} else {
	// A completed routine check (every five minutes) would bury the rest.
	$search_criteria['hide_routine'] = true;
}

$jobs = new MultiManagementJob($search_criteria, [$sort => $sdirection], $numperpage, $offset);
$numrecords = $jobs->count_all();
$jobs->load();

// Load all nodes for filter dropdown and name lookup
$all_nodes = new MultiManagedNode($show_all ? [] : ['deleted' => false], ['mgn_name' => 'ASC']);
$all_nodes->load();
$node_map = [];
foreach ($all_nodes as $n) {
	$node_map[$n->key] = $n->get('mgn_name');
}

$page = new AdminPage();
$page->admin_header([
	'menu-id' => 'server-manager',
	'page_title' => 'Jobs',
	'readable_title' => 'Jobs',
	'breadcrumbs' => [
		'Server Manager' => '/admin/server_manager',
		'Jobs' => '',
	],
	'session' => $session,
]);

// Filter bar
?>
<div class="card mb-3">
	<div class="card-body">
		<form method="get" class="row g-2 align-items-end">
			<div class="col-auto">
				<label class="form-label">Site</label>
				<select name="node_id" class="form-control form-control-sm">
					<option value="">All Sites</option>
					<?php foreach ($all_nodes as $n): ?>
						<option value="<?php echo $n->key; ?>" <?php echo (isset($_GET['node_id']) && $_GET['node_id'] == $n->key) ? 'selected' : ''; ?>><?php echo htmlspecialchars($n->get('mgn_name') . ($n->get('mgn_delete_time') ? ' (hidden)' : '')); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="col-auto">
				<label class="form-label">Status</label>
				<select name="status" class="form-control form-control-sm">
					<option value="">All</option>
					<?php foreach (['queued', 'pending', 'running', 'completed', 'failed', 'cancelled'] as $s): ?>
						<option value="<?php echo $s; ?>" <?php echo (isset($_GET['status']) && $_GET['status'] === $s) ? 'selected' : ''; ?>><?php echo ucfirst($s); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="col-auto">
				<label class="form-label">Type</label>
				<select name="job_type" class="form-control form-control-sm">
					<option value="">All</option>
					<?php foreach (ManagementJob::filterTypes(true) as $t): ?>
						<option value="<?php echo $t; ?>" <?php echo (isset($_GET['job_type']) && $_GET['job_type'] === $t) ? 'selected' : ''; ?>><?php echo str_replace('_', ' ', $t); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="col-auto">
				<button type="submit" class="btn btn-sm btn-primary">Filter</button>
				<a href="/admin/server_manager/jobs" class="btn btn-sm btn-outline-secondary">Clear</a>
			</div>
			<div class="col-auto">
				<label><input type="checkbox" name="show_all" value="1" <?php echo $show_all ? 'checked' : ''; ?>> Include hidden sites</label>
			</div>
		</form>
	</div>
</div>
<?php

$headers = ['ID', 'Site', 'Type', 'Status', 'Progress', 'Created', 'Duration'];
$pager = new Pager(['numrecords' => $numrecords, 'numperpage' => $numperpage]);
$table_options = [
	'title' => 'Jobs',
	'sortoptions' => [
		'ID' => 'mjb_management_job_id',
		'Type' => 'mjb_job_type',
		'Status' => 'mjb_status',
	],
];
$page->tableheader($headers, $table_options, $pager);

foreach ($jobs as $job) {
	$status_class = match($job->get('mjb_status')) {
		'completed' => 'success',
		'failed' => 'danger',
		'running' => 'primary',
		'cancelled' => 'secondary',
		default => 'warning',
	};

	$node_id = $job->get('mjb_mgn_managed_node_id');
	$node_name = $node_id && isset($node_map[$node_id]) ? $node_map[$node_id] : ($node_id ? "#{$node_id}" : 'Local');

	$progress = $job->get('mjb_current_step') . '/' . $job->get('mjb_total_steps');

	$duration = '';
	if ($job->get('mjb_started_time') && $job->get('mjb_completed_time')) {
		$diff = strtotime($job->get('mjb_completed_time')) - strtotime($job->get('mjb_started_time'));
		$duration = $diff < 60 ? "{$diff}s" : round($diff / 60, 1) . 'm';
	} elseif ($job->get('mjb_started_time')) {
		$diff = time() - strtotime($job->get('mjb_started_time'));
		$duration = ($diff < 60 ? "{$diff}s" : round($diff / 60, 1) . 'm') . '...';
	}

	$rowvalues = [];
	array_push($rowvalues, Markup::format('<a href="/admin/server_manager/job_detail?job_id=%d">#%d</a>', $job->key, $job->key));
	array_push($rowvalues, $node_name);
	array_push($rowvalues, str_replace('_', ' ', $job->get('mjb_job_type')));
	array_push($rowvalues, Markup::format('<span class="badge bg-%s">%s</span>', $status_class, $job->get('mjb_status')));
	array_push($rowvalues, $progress);
	array_push($rowvalues, $job->get_local('mjb_create_time', 'M j, g:i A'));
	array_push($rowvalues, $duration);

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
