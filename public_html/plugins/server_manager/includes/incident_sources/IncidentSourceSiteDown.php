<?php
/**
 * IncidentSourceSiteDown — plane:site_down: uptime monitoring says the site
 * is down (incident_triage.md, Types; WP2).
 *
 * Reads what RunNodeUptimeChecks stored: mgn_uptime_last_status is 'down'
 * after two failing probes in a row, and goes back to 'up' on the first that
 * passes. A probe that could not conclude (this machine's own resolver
 * failed, the check is misconfigured) never changes it, so it never opens
 * or clears this incident. Critical: visitors cannot reach the site.
 *
 * Not while the data root the site lives on was stopped by hand: that is
 * IncidentSourceDataRootStopped, a warning on the machine.
 *
 * @version 1.4 - a site whose name does not lead to its server yet is closed saying so, not that it answers again
 * @version 1.3 - waits for the host report only while the machine's agent is checking in
 *                (IncidentSourceDataRootStopped::agent_answering)
 * @version 1.2 - an IncidentSourceWithoutAgent: still asked about a node whose agent moved away
 * @version 1.1 - waits, up to IncidentSourceDataRootStopped::HOLD_SECONDS, for the machine's host report it asked
 *                for, then stands down while the site's data root was stopped by hand (reviewer2 B17 D2)
 * @version 1.0
 */
class IncidentSourceSiteDown implements IncidentSourceWithoutAgent {

	const NAME = 'plane:site_down';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (!$node->get('mgn_enabled') || !$node->get('mgn_uptime_enabled')) {
			return null;
		}
		if ((string)$node->get('mgn_uptime_last_status') !== 'down') {
			return null;
		}
		if (IncidentSourceDataRootStopped::stopped_for($node) !== null
				|| IncidentSourceDataRootStopped::awaiting_report($node, 'mgn_uptime_down_since')) {
			return null;
		}
		$detail = array();
		$url = trim((string)$node->get('mgn_site_url'));
		if ($url !== '') {
			$detail['Site'] = $url;
		}
		$detail['Check'] = (string)$node->get('mgn_uptime_check_type');
		$since = trim((string)$node->get('mgn_uptime_down_since'));
		if ($since !== '') {
			$detail['Down since'] = $since . ' UTC';
		}
		$why = trim((string)$node->get('mgn_uptime_down_reason'));
		if ($why !== '') {
			$detail['What the check saw'] = $why;
		}
		return array(
			'title'    => 'The site does not answer',
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'detail'   => $detail,
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if (!$node->get('mgn_enabled') || !$node->get('mgn_uptime_enabled')) {
			return 'Uptime monitoring for this node was turned off, so whether the site answers is no longer checked.';
		}
		if (IncidentSourceDataRootStopped::stopped_for($node) !== null) {
			return 'Its data root was stopped by hand, which its machine\'s incident says; the site is down until it is started again.';
		}
		if (NodeMonitorHealth::awaiting_buyer_address($node)) {
			return 'Its name does not lead to this server, so what was checked was another machine. The site is checked once its owner\'s address record points here.';
		}
		return 'The site answers again.';
	}
}
?>
