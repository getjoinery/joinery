<?php
/**
 * What the events plugin records about a user (plugin.json, contract
 * user_facts; includes/UserFacts.php). Answers staff only.
 *
 * @version 1.0
 */
class EventUserFacts {

	/** The user's ten most recent event registrations, or null when there are none. */
	public static function recentRegistrations(int $user_id, string $audience, array $context): ?array {
		$rows = array();
		foreach (new MultiEventRegistrant(array('user_id' => $user_id), array('evr_create_time' => 'DESC'), 10) as $registrant) {
			$event_id = intval($registrant->get('evr_evt_event_id'));
			$name = '';
			try {
				$event = new Event($event_id, TRUE);
				$name = $event->key ? (string)$event->get('evt_name') : '';
			} catch (Throwable $e) {
				// The event's row is gone; the registration is still shown.
			}
			$rows[] = array('text' => $name !== '' ? $name : 'Event #' . $event_id);
		}
		return $rows ? array('title' => 'Recent registrations', 'rows' => $rows) : null;
	}
}
