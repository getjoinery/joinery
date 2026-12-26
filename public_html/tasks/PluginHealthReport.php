<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

/**
 * PluginHealthReport — records the provisioning checks a plugin declares
 * `"fleet_report": true` (PluginProvisioning::recordFleetReport()).
 *
 * A management node learns a node's status from a report the node's agent
 * gathers out of the database without running PHP, so a plugin's own check
 * reaches it only as a recorded result. This is what records it. The node's
 * status carries the record as plugin_checks, and a check that does not pass
 * fails the node's health there.
 *
 * The same record carries which local forks in use lack a security fix their
 * original has (ForkSecurity), which is what makes a site with a fork ask its
 * upgrade source once a day with nobody opening a page.
 *
 * @version 1.2 - the record carries what the site's local forks lack
 * @version 1.1 - also records the setup wizard's progress (SetupProgressReport), which changes outside the
 *                wizard too: a passkey added on the profile page, a plugin bundle re-run
 * @version 1.0
 */
class PluginHealthReport implements ScheduledTaskInterface {

	public function run(array $config) {
		$report = PluginProvisioning::recordFleetReport();
		$failing = array();
		foreach ($report['checks'] as $check) {
			if ($check['state'] !== 'verified' && $check['state'] !== 'reachable') {
				$failing[] = $check['plugin'] . '/' . $check['key'] . ' ' . $check['state'];
			}
		}
		$message = count($report['checks']) . ' check' . (count($report['checks']) === 1 ? '' : 's') . ' recorded';
		if (count($failing)) {
			$message .= '; not passing: ' . implode(', ', $failing);
		}
		$lacking = is_array($report['fork_security'] ?? null)
			? count((array)($report['fork_security']['lacking'] ?? array())) + (int)($report['fork_security']['more'] ?? 0) : 0;
		if ($lacking > 0) {
			$message .= '; ' . $lacking . ' local fork' . ($lacking === 1 ? ' lacks' : 's lack') . ' a security fix';
		}
		SetupProgressReport::record();
		return array('status' => 'success', 'message' => $message);
	}
}
