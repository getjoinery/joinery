<?php
/**
 * PruneCalls — the hourly cleanup of Joinery Calls (specs/calls_plugin.md §10).
 *
 * Deletes rooms that ended or sat idle past joinery_calls_idle_hours (their
 * participants and waiting signals go with them), and signals nobody
 * fetched in five minutes. Through the models: Calls::prune().
 *
 * @version 1.0
 */
class PruneCalls implements ScheduledTaskInterface {

	public function run(array $config) {
		$done = Calls::prune();
		return array('status' => 'success',
			'message' => 'Deleted ' . $done['rooms'] . ' call(s) and ' . $done['signals'] . ' unfetched handshake message(s).');
	}
}
