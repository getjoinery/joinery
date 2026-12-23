<?php
/** @joinery-test
 * name: scheduled_task_status_words
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [public_html/tasks/*.php, public_html/plugins/**tasks/*.php]
 */
/**
 * The words a scheduled task ends a run with.
 *
 * A task returns its own status word and the runner stores it as given
 * (utils/process_scheduled_tasks.php), so sct_last_run_status is a closed list
 * only as long as every task keeps to the words below. Two readers count on
 * it: the Scheduled Tasks page, and the node agent's cron_health
 * (observe_check_status_cron.go), which counts a task as failing when its last
 * status is exactly 'error'. A task that returned 'failed' would read as
 * healthy on every management node.
 *
 * This reads every task's source and fails on a status word outside the list.
 * A new failure word is added here AND to the agent's count, never here alone.
 *
 * A rule about the source tree, so it runs on the development box only.
 */
require_once __DIR__ . '/../lib/harness.php';
harness_boot();

$KNOWN = array('success', 'skipped', 'skip', 'done', 'retry', 'error');
$FAILURE = array('error');

$root = dirname(__DIR__, 2);
$files = array_merge(glob($root . '/tasks/*.php') ?: array(), glob($root . '/plugins/*/tasks/*.php') ?: array());

section('Every status word a task returns is a known one');
check(count($files) > 20, 'the task files were found', count($files) . ' files');
$seen = array();
$unknown = array();
foreach ($files as $file) {
	foreach (file($file) as $n => $line) {
		// A status entry of a returned array: 'status' => WORD, or a choice of words.
		if (!preg_match('/\'status\'\s*=>\s*(.+)$/', $line, $m)) { continue; }
		preg_match_all('/\'([a-z_]+)\'(?!\s*\])/', $m[1], $words);
		foreach ($words[1] as $word) {
			// Stop at the entry's end: a word after the first comma outside quotes is another key.
			$before = substr($m[1], 0, strpos($m[1], "'" . $word . "'"));
			if (strpos($before, ',') !== false) { break; }
			$seen[$word] = true;
			if (!in_array($word, $KNOWN, true)) {
				$unknown[] = substr($file, strlen($root) + 1) . ':' . ($n + 1) . " '" . $word . "'";
			}
		}
	}
}
check($unknown === array(), 'no task returns a status word outside ' . implode(', ', $KNOWN), implode('; ', array_slice($unknown, 0, 8)));
check(isset($seen['success']) && isset($seen['error']) && isset($seen['skipped']), 'the read found the words tasks do return', implode(', ', array_keys($seen)));

section('The runner writes the same failure word');
$runner = (string)file_get_contents($root . '/utils/process_scheduled_tasks.php');
check(substr_count($runner, "'error'") >= 2, 'the runner marks a task it could not run with error');

section('The agent counts exactly the failure words');
$agent = (getenv('JOINERY_AGENT_SOURCE') ?: '/home/user1/joinery-agent') . '/primitives/observe_check_status_cron.go';
if (is_readable($agent)) {
	$src = (string)file_get_contents($agent);
	check(substr_count($src, "sct_last_run_status = 'error'") === 1 && $FAILURE === array('error'),
		'cron_health counts a task as failing on the one failure word');
} else {
	check(true, 'the agent source is not on this box: not checked here');
}

harness_finish();
