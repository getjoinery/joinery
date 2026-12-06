<?php
/**
 * AdvanceHandovers - each open management handover row, one step a tick
 * (specs/management_handover.md). The giver sends, asks the machine to move,
 * vouches and lets go; the receiver approves the vouched join and finishes.
 *
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class AdvanceHandovers implements ScheduledTaskInterface {

	public function run(array $config) {
		$n = ManagementHandover::advance();
		return array('status' => 'success',
			'message' => $n ? "Moved {$n} handover row(s) along." : 'No handover under way.');
	}
}
