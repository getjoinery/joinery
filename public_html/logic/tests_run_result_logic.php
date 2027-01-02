<?php
/**
 * API action: tests_run_result — the outcome of a run tests_run started.
 * Powers the superadmin test dashboard at /tests/, which asks every couple of
 * seconds until the run is done.
 *
 * POST /api/v1/action/tests_run_result (browser session, permission 10).
 * Params: run_id — what tests_run answered.
 * Answers {done: false} while the run goes on, and {done: true, run, exit}
 * once it has finished, with the runner's aggregate contract verbatim under run.
 *
 * A run whose process is gone before it finished (killed, a restart) is
 * reported as stopped, so the page does not wait for it forever.
 *
 * @version 1.0.1
 */

function tests_run_result_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('logic/tests_run_logic.php'));

	$session = SessionControl::get_instance();
	if (!Access::decide(10, $session)) {
		return LogicResult::error('Superadmin permission required.');
	}
	$run_id = isset($input['run_id']) ? (string)$input['run_id'] : '';
	// Sixteen hex characters, as tests_run makes them: nothing else names a file.
	if (!preg_match('/^[0-9a-f]{16}$/', $run_id)) {
		return LogicResult::error('Unknown test run.');
	}
	$dir = tests_run_dir(rtrim(PathHelper::getIncludePath(''), '/'));
	if ($dir === null) {
		return LogicResult::error('Unknown test run.');
	}
	$base = $dir . '/' . $run_id;
	if (!is_file($base . '.json')) {
		if (is_file($base . '.part')) {
			// The id is written as the run starts; until then it is still starting.
			$pid = is_file($base . '.pid') ? (int)trim((string)@file_get_contents($base . '.pid')) : 0;
			// No id a minute after the start: the launch itself died.
			$never_started = $pid === 0 && @filemtime($base . '.part') < time() - 60;
			if (($never_started || ($pid > 0 && !is_dir('/proc/' . $pid))) && !is_file($base . '.json')) {
				return LogicResult::error('The run stopped without a result: the runner was killed or the server restarted.');
			}
			return LogicResult::render(array('done' => false));
		}
		return LogicResult::error('Unknown test run: it was never started here, or it finished more than a day ago.');
	}
	$stdout = (string)@file_get_contents($base . '.json');
	$stderr = (string)@file_get_contents($base . '.err');
	$exit = is_file($base . '.exit') ? (int)trim((string)@file_get_contents($base . '.exit')) : null;

	$run = json_decode(trim($stdout), true);
	if (!is_array($run)) {
		return LogicResult::error('Runner produced no parseable result'
			. ($stderr !== '' ? ': ' . substr(trim($stderr), -300) : '.'));
	}
	return LogicResult::render(array('done' => true, 'run' => $run, 'exit' => $exit));
}

function tests_run_result_logic_descriptor() {
	return array(
		'requires_session' => true,
		'auth' => array('requires_browser_session' => true, 'min_user_permission' => 10),
		'description' => 'The result of a test run tests_run started, or that it is still running',
		'input' => [
			'run_id' => ['type' => 'string', 'required' => true, 'label' => 'The run tests_run started'],
		],
	);
}
