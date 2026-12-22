<?php
/** @joinery-admin class=restricted */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('adm/logic/admin_errors_logic.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

$session = SessionControl::get_instance();
$session->set_return();

$page_vars = process_logic(admin_errors_logic(array_merge($_GET, $_POST)));

$page = new AdminPage();
$settings = Globalvars::get_instance();

$page->admin_header([
	'menu-id' => 'errors',
	'page_title' => 'System Errors',
	'readable_title' => 'System Error Management',
	'breadcrumbs' => NULL,
	'session' => $session,
]);

// View toggle buttons
?>
<div class="btn-toolbar mb-3" role="toolbar">
	<div class="btn-group mr-2" role="group">
		<a href="?view=recent" class="btn btn-<?= $page_vars['view'] === 'recent' ? 'primary' : 'outline-secondary' ?>">
			Recent Errors
		</a>
		<a href="?view=grouped" class="btn btn-<?= $page_vars['view'] === 'grouped' ? 'primary' : 'outline-secondary' ?>">
			Grouped View
		</a>
		<a href="?view=database" class="btn btn-<?= $page_vars['view'] === 'database' ? 'primary' : 'outline-secondary' ?>">
			Database Errors
		</a>
	</div>
</div>

<?php

// Set up table based on view type
if ($page_vars['view'] === 'database') {
	$headers = array("Delete", "User", "Type", "Time", "Error", "File", "Line", "Context");
	$sortoptions = array();
	$title = 'Database Error Log';
} elseif ($page_vars['view'] === 'grouped') {
	$headers = array("Count", "Level", "Type", "Message", "Location", "Last Seen", "Details");
	$sortoptions = array(
		"Count" => "count",
		"Last Seen" => "time",
		"Type" => "type"
	);
	$title = 'Grouped File Errors';
} else {
	$headers = array("Timestamp", "Level", "Type", "Message", "Location", "User");
	$sortoptions = array(
		"Timestamp" => "time",
		"Type" => "type"
	);
	$title = 'Recent File Errors';
}

$pager = new Pager(array('numrecords' => $page_vars['numrecords'], 'numperpage' => $page_vars['numperpage']));
$table_options = array(
	'sortoptions' => $sortoptions,
	'title' => $title,
	'search_on' => FALSE
);

$page->tableheader($headers, $table_options, $pager);

// Display rows based on view
if ($page_vars['view'] === 'database') {
	// Database errors - original functionality
	foreach ($page_vars['errors'] as $error) {
		$user_name = '';
		if($error->get('err_usr_user_id')) {
			$user = new User($error->get('err_usr_user_id'), TRUE);
			$user_name = $user->display_name();
		}

		$rowvalues = array();
		$delete_string = Markup::of(AdminPage::action_button('Delete', '/admin/admin_errors_delete', [
			'hidden' => ['message' => base64_encode($error->get('err_message')), 'file' => $error->get('err_file'), 'line' => $error->get('err_line')],
			'confirm' => 'Delete this error record?',
		]));

		array_push($rowvalues, $delete_string);
		array_push($rowvalues, $user_name);
		array_push($rowvalues, $error->get('err_level'));
		array_push($rowvalues, LibraryFunctions::convert_time($error->get('err_create_time'), "UTC", $session->get_timezone(), 'M j, h:ia'));
		array_push($rowvalues, (string)$error->get('err_message'));
		// Break up long file paths every 3 slashes
		$file_path = $error->get('err_file');
		$file_pieces = array();
		foreach (preg_split('/(\/[^\/]*\/[^\/]*\/[^\/]*)/', (string)$file_path, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece_index => $file_piece) {
			$file_pieces[] = $file_piece;
			if ($piece_index % 2 === 1) {
				$file_pieces[] = Markup::of('<wbr>');
			}
		}
		$file_display = Markup::format('<small class="text-monospace" style="max-width: 250px; display: inline-block;">%s</small>', Markup::join($file_pieces));
		array_push($rowvalues, $file_display);
		array_push($rowvalues, $error->get('err_line'));
		$context_text = GeneralError::context_text((string)$error->get('err_context'));
		array_push($rowvalues, Markup::format('<pre>%s</pre>', $context_text));

		$page->disprow($rowvalues);
	}
} elseif ($page_vars['view'] === 'grouped') {
	// Grouped file errors
	foreach ($page_vars['file_errors'] as $hash => $error) {
		$rowvalues = array();

		// Count badge - use inline styles to ensure visibility
		$count_html = Markup::format('<span class="badge" style="background-color: #dc3545; color: white; padding: 3px 8px;">%s</span>', $error['count']);
		array_push($rowvalues, $count_html);

		// Level badge - use inline styles with different colors for each level
		$levelColor = '#6c757d'; // default secondary color
		switch($error['level']) {
			case 'CRITICAL': $levelColor = '#dc3545'; break; // red
			case 'ERROR': $levelColor = '#fd7e14'; break;    // orange
			case 'WARNING': $levelColor = '#ffc107'; break;  // yellow
			case 'INFO': $levelColor = '#17a2b8'; break;     // teal/info color
			case 'SECURITY': $levelColor = '#212529'; break; // dark
		}
		$level_html = Markup::format('<span class="badge" style="background-color: %s; color: white; padding: 3px 8px;">%s</span>', $levelColor, $error['level']);
		array_push($rowvalues, $level_html);

		// Type
		array_push($rowvalues, $error['type']);

		// Message (truncated)
		$message = mb_substr($error['message'], 0, 100);
		if (mb_strlen($error['message']) > 100) $message .= '...';
		array_push($rowvalues, $message);

		// Location
		$location = $error['file'] !== '' ? basename($error['file']) . ':' . $error['line'] : '';
		array_push($rowvalues, Markup::format('<small class="text-monospace">%s</small>', $location));

		// Last seen
		array_push($rowvalues, LibraryFunctions::convert_time(
			date('Y-m-d H:i:s', $error['last_unix']),
			"UTC",
			$session->get_timezone(),
			'M j, h:ia'
		));

		// Details expandable
		$details_pieces = array();
		$details_pieces[] = Markup::of('<details><summary>View</summary>');
		$details_pieces[] = Markup::of('<div style="padding: 10px; background: #f8f9fa; margin-top: 10px;">');
		$details_pieces[] = Markup::format('<strong>Full Path:</strong> %s<br>', $error['file']);
		$details_pieces[] = Markup::format('<strong>First Seen:</strong> %s<br>', $error['first_seen']);
		$details_pieces[] = Markup::format('<strong>Last Seen:</strong> %s<br>', $error['last_seen']);

		if (!empty($error['user_ids'])) {
			$details_pieces[] = Markup::format('<strong>Affected Users:</strong> %s<br>', implode(', ', $error['user_ids']));
		}

		if (!empty($error['request_uris'])) {
			$details_pieces[] = Markup::of('<strong>Sample URIs:</strong><br>');
			foreach (array_slice($error['request_uris'], 0, 3) as $uri) {
				$details_pieces[] = Markup::format('&nbsp;&nbsp;• %s<br>', $uri);
			}
		}

		if (!empty($error['sample_trace'])) {
			$details_pieces[] = Markup::of('<strong>Stack Trace:</strong><pre style="font-size: 0.8rem; max-height: 200px; overflow-y: auto;">');
			foreach ($error['sample_trace'] as $i => $frame) {
				$details_pieces[] = '#' . $i . ' ' . ($frame['file'] ?? 'unknown') . ':' . ($frame['line'] ?? '?');
				if (!empty($frame['function'])) {
					$details_pieces[] = ' ' . $frame['function'] . '()';
				}
				$details_pieces[] = "\n";
			}
			$details_pieces[] = Markup::of('</pre>');
		}

		$details_pieces[] = Markup::of('</div></details>');
		array_push($rowvalues, Markup::join($details_pieces));

		$page->disprow($rowvalues);
	}
} else {
	// Recent file errors view
	foreach ($page_vars['file_errors'] as $error) {
		$rowvalues = array();

		// Timestamp - use unix_time if available, fallback to parsing timestamp
		if ($error['unix_time']) {
			$formatted_time = LibraryFunctions::convert_time(
				date('Y-m-d H:i:s', $error['unix_time']),
				"UTC",
				$session->get_timezone(),
				'M j, h:ia'
			);
		} else {
			// Fallback for timestamps that couldn't be parsed
			$formatted_time = date('M j, h:ia', strtotime($error['timestamp']));
		}
		array_push($rowvalues, $formatted_time);

		// Level badge - use inline styles with different colors for each level
		$levelColor = '#6c757d'; // default secondary color
		switch($error['level']) {
			case 'CRITICAL': $levelColor = '#dc3545'; break; // red
			case 'ERROR': $levelColor = '#fd7e14'; break;    // orange
			case 'WARNING': $levelColor = '#ffc107'; break;  // yellow
			case 'INFO': $levelColor = '#17a2b8'; break;     // teal/info color
			case 'SECURITY': $levelColor = '#212529'; break; // dark
		}
		$level_html = Markup::format('<span class="badge" style="background-color: %s; color: white; padding: 3px 8px;">%s</span>', $levelColor, $error['level']);
		array_push($rowvalues, $level_html);

		// Type
		array_push($rowvalues, $error['type']);

		// Message
		array_push($rowvalues, $error['message']);

		// Location
		$location = $error['file'] !== '' ? basename($error['file']) . ':' . $error['line'] : '';
		array_push($rowvalues, Markup::format('<small class="text-monospace">%s</small>', $location));

		// User
		if ($error['user_id']) {
			$user_display = 'User #' . $error['user_id'];
			try {
				$user = new User($error['user_id'], TRUE);
				$user_display = $user->display_name();
			} catch (Exception $e) {
				// Keep default display
			}
			array_push($rowvalues, $user_display);
		} else {
			array_push($rowvalues, Markup::of('<span class="text-muted">Guest</span>'));
		}

		$page->disprow($rowvalues);
	}
}

$page->endtable($pager);

if (($page_vars['view'] !== 'database') && empty($page_vars['file_errors'])) {
	echo $page_vars['log_problem'] !== null
		? '<div class="alert alert-warning">' . htmlspecialchars($page_vars['log_problem']) . '</div>'
		: '<div class="alert alert-info">' . htmlspecialchars($page_vars['log_since'] !== null
			? 'No errors since ' . LibraryFunctions::convert_time(date('Y-m-d H:i:s', $page_vars['log_since']), 'UTC', $session->get_timezone(), 'M j, h:ia') . '.'
			: 'The error log is empty.') . '</div>';
}

// Show parsing statistics for grouped view
if ($page_vars['view'] === 'grouped') {
	$stats = $page_vars['parsing_stats'];
	echo '<div class="alert alert-info mt-3">';
	echo '<strong>Parsing Statistics:</strong><br>';
	echo 'Individual errors parsed: ' . number_format($stats['errors_parsed'] ?? 0) . '<br>';
	echo 'Unique error groups created: ' . number_format($stats['groups_created'] ?? 0);
	echo '</div>';
}

$page->admin_footer();
?>
