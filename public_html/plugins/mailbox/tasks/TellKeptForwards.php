<?php
/**
 * TellKeptForwards - Scheduled Task
 *
 * Tells the people of a forwarding address of the mail it kept because it
 * could not be forwarded, at most once a day for one address. The work is in
 * KeptForwards::announce().
 *
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class TellKeptForwards implements ScheduledTaskInterface {

	public function run(array $config) {
		$told = KeptForwards::announce();
		return array('status' => 'success', 'message' => $told === 0 ? 'Nothing to tell'
			: 'Told of kept mail at ' . $told . ' address' . ($told === 1 ? '' : 'es'));
	}
}
