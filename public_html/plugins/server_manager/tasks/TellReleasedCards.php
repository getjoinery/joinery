<?php
/**
 * TellReleasedCards - passes the card numbers a release recorded on to where
 * cards are followed (spec issue_tracking, WP5). The work is
 * ReleaseTrackedRefs::deliver().
 *
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class TellReleasedCards implements ScheduledTaskInterface {

	public function run(array $config) {
		$d = ReleaseTrackedRefs::deliver();
		if ($d['releases'] === 0) {
			return array('status' => 'success', 'message' => 'No new release names a card.');
		}
		return array('status' => 'success', 'message' => $d['releases'] . ' release(s) told ' . $d['cards'] . ' card(s); '
			. $d['tickets'] . ' followed item(s) heard the version.');
	}
}
