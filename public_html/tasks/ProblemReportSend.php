<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

/**
 * ProblemReportSend — retry problem reports that have not reached the
 * support site yet.
 *
 * A report is sent once when the member presses Send. If that fails (the
 * support site is down, the network is out) the row is left queued or
 * failed, and this hourly pass tries again, up to ProblemReport::MAX_ATTEMPTS
 * tries in all. After that the row stays failed with its reason, which the
 * admin Problem Reports page shows. Nothing is sent while the operator's
 * problem_reports_send switch is off.
 *
 * It is also how automatic reports leave (specs/implemented/bug_reports.md, Part 2): a new
 * fault goes as a report, and recurrences counted since the last send go as a
 * count the receiver adds to the report it holds.
 *
 * The same pass asks the support site how the reports members sent stand
 * (ProblemReport::askStatus()) and tells each member whose problem is fixed in
 * the version this site runs (ProblemReport::tellFixed()).
 *
 * @version 1.2.1 - wording: reports go to the support site (ProblemReport::destinationUrl())
 * @version 1.2.0 - asks the upgrade source how members' reports stand, and tells a member whose problem is fixed here
 * @version 1.1.0 - sends automatic reports and their counts
 * @version 1.0.0
 */
class ProblemReportSend implements ScheduledTaskInterface {
	public function run(array $config) {
		if (!ProblemReport::sendingEnabled()) {
			return array('status' => 'skipped', 'message' => 'Sending problem reports is switched off on this site.');
		}
		list($sent, $failed) = ProblemReport::sendDue();
		// Then hear how the reports members sent stand, and tell each member
		// whose problem is fixed in the version this site runs.
		$asked = ProblemReport::askStatus();
		$told = ProblemReport::tellFixed();
		$heard = $asked['asked'] > 0
			? ' Asked about ' . $asked['asked'] . ', ' . $asked['answered'] . ' answered' . ($asked['error'] !== null ? ' (' . $asked['error'] . ')' : '') . '.'
			: '';
		$heard .= $told > 0 ? ' ' . $told . ' member(s) told their problem is fixed.' : '';
		if ($sent === 0 && $failed === 0) {
			return array('status' => 'success', 'message' => 'No problem reports waiting to send.' . $heard, 'run_chain' => false);
		}
		return array(
			'status'  => 'success',
			'message' => $sent . ' problem report(s) sent, ' . $failed . ' not sent yet.' . $heard,
		);
	}
}
