<?php
/**
 * SweepUnsentAttachments - Scheduled Task
 *
 * A photo is uploaded before it is sent, and it is sealed only with the
 * message that carries it. One that was never sent is deleted a day later
 * (MessengerUploads::sweepUnsent()).
 *
 * @version 1.0
 */
class SweepUnsentAttachments implements ScheduledTaskInterface {

	public function run(array $config) {
		$gone = MessengerUploads::sweepUnsent();
		return array('status' => 'success', 'message' => $gone === 0
			? 'No unsent attachments to delete.' : 'Deleted ' . $gone . ' attachment(s) nobody sent.');
	}
}
