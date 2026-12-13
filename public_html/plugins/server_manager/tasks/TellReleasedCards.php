<?php
/**
 * TellReleasedCards - tells the cards that were finished when the release
 * this site runs was published that it shipped them. The work is
 * ReleasedCards::deliver().
 *
 * @version 2.0 - reads the running release's own statement; a release records no card
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class TellReleasedCards implements ScheduledTaskInterface {

	public function run(array $config) {
		return array('status' => 'success', 'message' => ReleasedCards::deliver()['note']);
	}
}
