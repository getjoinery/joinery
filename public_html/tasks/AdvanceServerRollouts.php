<?php
/**
 * AdvanceServerRollouts - moves every live ServerRollout one step each cron
 * pass (specs/server_rollouts.md D2). The report that finishes a run arrives
 * at ServerRolloutEndpoint; this keeps time and makes the provider calls.
 *
 * @version 1.0
 */

class AdvanceServerRollouts implements ScheduledTaskInterface {

	public function run(array $config) {
		$runs = new MultiServerRollout(array('live' => true, 'deleted' => false), array('sro_server_rollout_id' => 'ASC'));
		if (count($runs) === 0) {
			return array('status' => 'skipped', 'message' => 'no live rollout');
		}
		$runner = new ServerRolloutRunner();
		$lines = array();
		foreach ($runs as $run) {
			try {
				$lines[] = 'run #' . intval($run->key) . ' (' . (string)$run->get('sro_payload') . '): ' . $runner->advance($run);
			} catch (\Throwable $e) {
				error_log('AdvanceServerRollouts: run ' . intval($run->key) . ' - ' . $e->getMessage());
				$lines[] = 'run #' . intval($run->key) . ': error - ' . $e->getMessage();
			}
		}
		return array('status' => 'success', 'message' => implode('; ', $lines));
	}
}
