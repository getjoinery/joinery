<?php
/** @joinery-test
 * name: uptime_probe_cadence
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */

/**
 * When a node is due for its uptime probe (RunNodeUptimeChecks::is_node_due).
 *
 * A node is probed on its own interval. Two cases come sooner, so that a site
 * going down and coming back are both seen within minutes on a five-minute
 * interval:
 *
 *   - a probe that just failed is confirmed CONFIRM_SECONDS later, not a whole
 *     interval later, and never sooner than that, so a restart shorter than
 *     it does not read as down;
 *   - a site that went down within DOWN_RECHECK_SECONDS is probed every pass;
 *     one down longer goes back to its interval.
 *
 * Nothing here is saved and nothing touches the network.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/RunNodeUptimeChecks.php'));

$task = new RunNodeUptimeChecks();
$ref  = new ReflectionMethod('RunNodeUptimeChecks', 'is_node_due');
$now  = '2026-12-20 18:30:00';
$ago  = function (int $seconds) use ($now): string { return date('Y-m-d H:i:s', strtotime($now) - $seconds); };

// A node last probed $checked_ago seconds ago, in the given state.
$due = function (int $checked_ago, string $status, int $failures, ?int $down_ago = null, int $interval = 300) use ($task, $ref, $now, $ago): bool {
	$n = new ManagedNode(NULL);
	$n->set('mgn_uptime_interval_seconds', $interval);
	$n->set('mgn_uptime_last_check', $ago($checked_ago));
	$n->set('mgn_uptime_last_status', $status);
	$n->set('mgn_uptime_consecutive_failures', $failures);
	$n->set('mgn_uptime_down_since', $down_ago === null ? null : $ago($down_ago));
	return $ref->invoke($task, $n, $now);
};

$confirm = RunNodeUptimeChecks::CONFIRM_SECONDS;
$recheck = RunNodeUptimeChecks::DOWN_RECHECK_SECONDS;

section('A site that answers keeps its interval');

check($due(60, 'up', 0) === false, 'up and probed a minute ago: not due');
check($due(299, 'up', 0) === false && $due(300, 'up', 0) === true, 'due when its interval has passed, not before');

section('A first failing probe is confirmed sooner');

check($due(60, 'up', 1) === false, 'one failure a minute ago: not yet, so a short restart is not called down');
check($due($confirm, 'up', 1) === true, 'the confirming probe is due CONFIRM_SECONDS after the failure, not an interval after');
check($due(60, 'up', 1, null, 60) === true, 'a node whose own interval is shorter keeps it');
check($confirm < 300 && RunNodeUptimeChecks::FAILURE_THRESHOLD === 2, 'down is still two failing probes in a row');

section('A site just gone down is probed every pass');

check($due(60, 'down', 2, 60) === true, 'down a minute ago, probed a minute ago: due, so its return is seen within the minute');
check($due(60, 'down', 14, $recheck - 1) === true, 'still every pass just inside DOWN_RECHECK_SECONDS');
check($due(60, 'down', 15, $recheck) === false, 'down longer than that: back to its interval');
check($due(300, 'down', 40, 86400) === true, 'and on its interval it is still probed');
check($due(60, 'locked', 0) === false, 'a locked machine keeps its interval');

harness_finish();
