<?php
/**
 * Scheduled Tasks Admin Logic
 *
 * Handles task discovery, activation, deactivation, configuration,
 * and run-now functionality.
 *
 * @version 1.10 - every action is a POST only: a link to this page runs, pauses and removes nothing
 * @version 1.9 - a task run now, or tried with Dry Run, has no database time limits, as when cron runs it
 * @version 1.8 - text is cut between characters, never inside one: the database refuses half a character, and the save recording a failure failed itself.
 * @version 1.7 - pause and resume clear a status left by an earlier retirement
 * @version 1.6 - Run Now and Dry Run refuse a task whose requires_plugins names an inactive plugin; the list says so live
 * @version 1.5 - no mailing lists loaded: select config fields resolve their own options
 * @version 1.4 - Run Now does not count a retry result as a run
 * @version 1.3
 */

require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_scheduled_tasks_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));

	$session = SessionControl::get_instance();

	$page_regex = '/\/admin\/admin_scheduled_tasks/';

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	if (LibraryFunctions::isFormSubmission() && isset($input['action'])) {
		$action = $input['action'];
		$message = null;
		$error = null;

		if ($action === 'activate') {
			$result = _handle_activate($input);
			$message = $result['message'] ?? null;
			$error = $result['error'] ?? null;
		}
		elseif ($action === 'pause' && isset($input['sct_scheduled_task_id'])) {
			$task = new ScheduledTask($input['sct_scheduled_task_id'], true);
			$task->assert_found();
			$task->set('sct_is_active', false);
			// A pause or resume is the operator's word: a status left by an
			// earlier retirement no longer applies (the reconcile restores
			// only rows still retired).
			if ($task->get('sct_last_run_status') === 'retired') {
				$task->set('sct_last_run_status', null);
			}
			$task->save();
			$message = 'Task "' . $task->get('sct_name') . '" paused.';
		}
		elseif ($action === 'resume' && isset($input['sct_scheduled_task_id'])) {
			$task = new ScheduledTask($input['sct_scheduled_task_id'], true);
			$task->assert_found();
			$task->set('sct_is_active', true);
			// A pause or resume is the operator's word: a status left by an
			// earlier retirement no longer applies (the reconcile restores
			// only rows still retired).
			if ($task->get('sct_last_run_status') === 'retired') {
				$task->set('sct_last_run_status', null);
			}
			$task->save();
			$message = 'Task "' . $task->get('sct_name') . '" resumed.';
		}
		elseif ($action === 'deactivate' && isset($input['sct_scheduled_task_id'])) {
			$task = new ScheduledTask($input['sct_scheduled_task_id'], true);
			$task->assert_found();
			$name = $task->get('sct_name');
			$task->soft_delete();
			$message = 'Task "' . $name . '" deactivated and removed. It can be re-activated from Available Tasks.';
		}
		elseif ($action === 'run_now' && isset($input['sct_scheduled_task_id'])) {
			Access::demand(10, $session);   // the task runs now, whatever it does
			$result = _handle_run_now($input['sct_scheduled_task_id']);
			$message = $result['message'] ?? null;
			$error = $result['error'] ?? null;
		}
		elseif ($action === 'dry_run' && isset($input['sct_scheduled_task_id'])) {
			Access::demand(10, $session);
			$result = _handle_dry_run($input['sct_scheduled_task_id']);
			if (isset($result['html'])) {
				// Dry run with HTML preview — don't redirect, render inline
				$session->save_message(new DisplayMessage(
					$result['message'] ?? 'Dry run complete',
					'Dry Run',
					$page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT,
					DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				// Store preview HTML in session for display after redirect
				$_SESSION['dry_run_preview_html'] = $result['html'];
				return LogicResult::redirect('/admin/admin_scheduled_tasks');
			}
			$message = $result['message'] ?? null;
			$error = $result['error'] ?? null;
		}
		elseif ($action === 'save' && isset($input['sct_scheduled_task_id'])) {
			$result = _handle_save($input);
			$message = $result['message'] ?? null;
			$error = $result['error'] ?? null;
		}

		// Save message/error to session
		if ($message) {
			$session->save_message(new DisplayMessage(
				$message, 'Success', $page_regex,
				DisplayMessage::MESSAGE_ANNOUNCEMENT,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}
		if ($error) {
			$session->save_message(new DisplayMessage(
				$error, 'Error', $page_regex,
				DisplayMessage::MESSAGE_ERROR,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}

		// Redirect to avoid form resubmission
		return LogicResult::redirect('/admin/admin_scheduled_tasks');
	}

	// Discover available tasks
	$discovered_tasks = _discover_tasks();

	// Load all non-deleted tasks from DB (active and inactive)
	$active_tasks_multi = new MultiScheduledTask(
		array('deleted' => false),
		array('sct_name' => 'ASC')
	);
	$active_tasks_multi->load();

	// Build list of task classes for cross-referencing
	$active_task_classes = array();
	$active_tasks = array();
	foreach ($active_tasks_multi as $task) {
		$active_task_classes[$task->get('sct_task_class')] = $task;
		$active_tasks[] = $task;
	}

	// Build available (not yet activated) tasks
	$available_tasks = array();
	foreach ($discovered_tasks as $class_name => $task_info) {
		// A task whose rows its owner makes ("activated_by_hand": false) is
		// never offered for activation here.
		if (($task_info['json']['activated_by_hand'] ?? true) === false) {
			continue;
		}
		if (!isset($active_task_classes[$class_name])) {
			$available_tasks[$class_name] = $task_info;
		}
	}

	// Check cron status
	$settings = Globalvars::get_instance();
	$last_cron_run = $settings->get_setting('scheduled_tasks_last_cron_run');
	$cron_is_active = false;
	if ($last_cron_run) {
		$last_run_dt = new DateTime($last_cron_run, new DateTimeZone('UTC'));
		$now_dt = new DateTime('now', new DateTimeZone('UTC'));
		$diff_seconds = $now_dt->getTimestamp() - $last_run_dt->getTimestamp();
		$cron_is_active = $diff_seconds < 1800; // 30 minutes
	}

	// Deployment environment flag (recorded at install, single source of truth)
	// drives which cron setup instructions the warning shows.
	$is_docker = $settings->get_setting('deployment_environment', true, true) === 'docker';

	// Load recipes for the "run on success" chooser. Only when joinery_ai is
	// present (Recipe autoloads by name); otherwise the chooser simply doesn't
	// appear. Disabled recipes are listed too so an operator can pre-wire one
	// — the runner skips any that aren't enabled at fire time.
	$chain_recipes = array();
	if (class_exists('Recipe')) {
		$recipe_multi = new MultiRecipe(array('deleted' => false), array('rcp_name' => 'ASC'));
		foreach ($recipe_multi as $r) {
			$chain_recipes[] = array(
				'id'      => (int)$r->key,
				'name'    => (string)$r->get('rcp_name'),
				'enabled' => (bool)$r->get('rcp_enabled'),
			);
		}
	}

	// Get site timezone for display
	$site_timezone = $settings->get_setting('default_timezone');
	if (!$site_timezone) {
		$site_timezone = 'America/New_York';
	}

	// Determine which active tasks support dry run
	require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
	$dry_run_supported = array();
	$retired_tasks = array();
	$waiting_for_plugins = array();
	foreach ($active_tasks as $task) {
		$task_class = $task->get('sct_task_class');
		$task_file = $task->resolve_task_file();
		// A task that needs a plugin that is off says so now, not only after
		// the runner's next skip has stamped the row.
		$missing_plugins = ScheduledTaskRegistry::missingRequiredPlugins(ScheduledTaskRegistry::metadataFor((string)$task_class));
		if ($missing_plugins) {
			$waiting_for_plugins[$task->key] = 'skipped: needs ' . implode(', ', $missing_plugins);
		}
		if ($task_file && file_exists($task_file)) {
			require_once($task_file);
			if (class_exists($task_class)) {
				$ref = new ReflectionClass($task_class);
				if ($ref->implementsInterface('ScheduledTaskDryRunnable')) {
					$dry_run_supported[$task->key] = true;
				}
			}
		} else {
			// Code file is gone — the task was removed or consolidated in a
			// deploy. Flag it live so the row reads as retired immediately,
			// rather than relying on the stored status, which is stale until
			// the reconcile on the next cron tick.
			$retired_tasks[$task->key] = true;
		}
	}

	// Retrieve dry run preview HTML from session (if any)
	$dry_run_preview_html = null;
	if (isset($_SESSION['dry_run_preview_html'])) {
		$dry_run_preview_html = $_SESSION['dry_run_preview_html'];
		unset($_SESSION['dry_run_preview_html']);
	}

	return LogicResult::render(array(
		'session' => $session,
		'active_tasks' => $active_tasks,
		'available_tasks' => $available_tasks,
		'discovered_tasks' => $discovered_tasks,
		'cron_is_active' => $cron_is_active,
		'last_cron_run' => $last_cron_run,
		'is_docker' => $is_docker,
		'chain_recipes' => $chain_recipes,
		'site_timezone' => $site_timezone,
		'dry_run_supported' => $dry_run_supported,
		'retired_tasks' => $retired_tasks,
		'waiting_for_plugins' => $waiting_for_plugins,
		'dry_run_preview_html' => $dry_run_preview_html,
	));
}

/**
 * Discover tasks by scanning /tasks/ and plugin task directories.
 *
 * The scan itself lives in ScheduledTaskRegistry so the cron runner,
 * PluginManager and update_database can reach it without requiring an admin
 * logic file.
 *
 * @return array  Keyed by class name, value is array with json data and source path
 */
function _discover_tasks() {
	require_once(PathHelper::getIncludePath('includes/ScheduledTaskRegistry.php'));
	return ScheduledTaskRegistry::discover();
}

/**
 * Handle task activation.
 */
function _handle_activate($input) {
	$class_name = $input['task_class'] ?? null;
	if (!$class_name) {
		return array('error' => 'No task class specified.');
	}

	// Discover to get JSON config
	$discovered = _discover_tasks();
	if (!isset($discovered[$class_name])) {
		return array('error' => 'Task class not found on disk.');
	}

	$json_data = $discovered[$class_name]['json'];
	if (($json_data['activated_by_hand'] ?? true) === false) {
		return array('error' => 'This task is not activated by hand: its rows are made by the feature that owns it.');
	}

	// Check if already activated
	$existing = new MultiScheduledTask(array('task_class' => $class_name, 'deleted' => false));
	if ($existing->count_all() > 0) {
		return array('error' => 'Task is already activated.');
	}

	// Create the DB row
	$task = new ScheduledTask(null);
	$task->set('sct_name', $json_data['name'] ?? $class_name);
	$task->set('sct_task_class', $class_name);
	$task->set('sct_is_active', true);

	// Track owning plugin if this task came from a plugin
	$source = $discovered[$class_name]['source'] ?? 'core';
	if (strpos($source, 'plugin:') === 0) {
		$task->set('sct_plugin_name', substr($source, strlen('plugin:')));
	}

	// Set defaults from JSON
	$task->set('sct_frequency', $json_data['default_frequency'] ?? 'daily');
	if (isset($json_data['default_day_of_week'])) {
		$task->set('sct_schedule_day_of_week', $json_data['default_day_of_week']);
	}
	if (isset($json_data['default_time'])) {
		$task->set('sct_schedule_time', $json_data['default_time']);
	}

	// Set config from POST if provided
	$config = array();
	$config_fields = $json_data['config_fields'] ?? array();
	foreach ($config_fields as $field_name => $field_def) {
		if (isset($input['config_' . $field_name])) {
			$config[$field_name] = $input['config_' . $field_name];
		}
	}
	if (!empty($config)) {
		$task->set('sct_task_config', json_encode($config));
	}

	$task->save();

	return array('message' => 'Task "' . $task->get('sct_name') . '" activated.');
}

/**
 * Handle "Run Now" action.
 */
function _handle_run_now($task_id) {
	require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

	$task = new ScheduledTask($task_id, true);
	$task->assert_found();
	$task_class = $task->get('sct_task_class');
	$task_file = $task->resolve_task_file();

	$missing_plugins = ScheduledTaskRegistry::missingRequiredPlugins(ScheduledTaskRegistry::metadataFor((string)$task_class));
	if ($missing_plugins) {
		return array('error' => $task->get('sct_name') . ' needs ' . implode(', ', $missing_plugins) . ', which is not active.');
	}

	if (!$task_file) {
		return array('error' => 'Could not resolve class file for ' . $task_class);
	}

	try {
		require_once($task_file);

		if (!class_exists($task_class)) {
			return array('error' => 'Class ' . $task_class . ' not found.');
		}

		$task_instance = new $task_class();

		if (!($task_instance instanceof ScheduledTaskInterface)) {
			return array('error' => 'Class does not implement ScheduledTaskInterface.');
		}

		$config = $task->get_task_config();
		// A task is written for the command line, where no time limit applies.
		DbConnector::lift_time_limits();
		$result = $task_instance->run($config);

		// Parse result (supports string or array with status+message)
		if (is_array($result)) {
			$status = $result['status'] ?? 'error';
			$run_message = $result['message'] ?? null;
		} else {
			$status = $result;
			$run_message = null;
		}

		// A 'retry' is not a run (process_scheduled_tasks.php): the next tick tries again.
		if ($status !== 'retry') {
			$task->set('sct_last_run_time', 'now()');
		}
		$task->set('sct_last_run_status', $status);
		$task->set('sct_last_run_message', $run_message);
		$task->save();

		$display = 'Task "' . $task->get('sct_name') . '" ran with result: ' . $status;
		if ($run_message) {
			$display .= ' — ' . $run_message;
		}
		return array('message' => $display);
	} catch (Exception $e) {
		$task->set('sct_last_run_time', 'now()');
		$task->set('sct_last_run_status', 'error');
		$task->set('sct_last_run_message', mb_substr($e->getMessage(), 0, 500));
		$task->save();
		return array('error' => 'Task error: ' . $e->getMessage());
	}
}

/**
 * Handle "Dry Run" action.
 */
function _handle_dry_run($task_id) {
	require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

	$task = new ScheduledTask($task_id, true);
	$task->assert_found();
	$task_class = $task->get('sct_task_class');
	$task_file = $task->resolve_task_file();

	$missing_plugins = ScheduledTaskRegistry::missingRequiredPlugins(ScheduledTaskRegistry::metadataFor((string)$task_class));
	if ($missing_plugins) {
		return array('error' => $task->get('sct_name') . ' needs ' . implode(', ', $missing_plugins) . ', which is not active.');
	}

	if (!$task_file) {
		return array('error' => 'Could not resolve class file for ' . $task_class);
	}

	try {
		require_once($task_file);

		if (!class_exists($task_class)) {
			return array('error' => 'Class ' . $task_class . ' not found.');
		}

		$task_instance = new $task_class();

		if (!($task_instance instanceof ScheduledTaskDryRunnable)) {
			return array('error' => 'Task does not support dry run.');
		}

		$config = $task->get_task_config();
		// As in a run: the task's own queries are written for the command line.
		DbConnector::lift_time_limits();
		$result = $task_instance->dryRun($config);

		$display = 'Dry run of "' . $task->get('sct_name') . '": ' . ($result['message'] ?? $result['status'] ?? 'complete');
		$result['message'] = $display;

		return $result;
	} catch (Exception $e) {
		return array('error' => 'Dry run error: ' . $e->getMessage());
	}
}

/**
 * Handle saving schedule and config changes.
 */
function _handle_save($input) {
	$task = new ScheduledTask($input['sct_scheduled_task_id'], true);
	$task->assert_found();

	// Update schedule
	if (isset($input['sct_frequency'])) {
		$valid_frequencies = array('every_run', 'hourly', 'daily', 'weekly');
		$freq = $input['sct_frequency'];
		if (in_array($freq, $valid_frequencies)) {
			$task->set('sct_frequency', $freq);
		}
	}

	if (isset($input['sct_schedule_day_of_week'])) {
		$dow = $input['sct_schedule_day_of_week'];
		$task->set('sct_schedule_day_of_week', ($dow === '' || $dow === 'daily') ? null : (int)$dow);
	}

	if (isset($input['sct_schedule_time'])) {
		$task->set('sct_schedule_time', $input['sct_schedule_time']);
	}

	// Update task config
	$task_class = $task->get('sct_task_class');
	$discovered = _discover_tasks();
	$config_fields = array();
	if (isset($discovered[$task_class])) {
		$config_fields = $discovered[$task_class]['json']['config_fields'] ?? array();
	}

	$config = $task->get_task_config();
	foreach ($config_fields as $field_name => $field_def) {
		if (isset($input['config_' . $field_name])) {
			$config[$field_name] = $input['config_' . $field_name];
		}
	}

	// "Run on success" recipe chain (universal, not task-specific config). The
	// checkbox list posts chain_recipes[] of recipe ids; absent = none checked,
	// which clears the selection.
	$picked = $input['chain_recipes'] ?? array();
	$config['run_on_success_recipes'] = array_values(array_unique(array_map('intval', (array)$picked)));

	$task->set('sct_task_config', json_encode($config));

	$task->save();

	return array('message' => 'Task "' . $task->get('sct_name') . '" updated.');
}
